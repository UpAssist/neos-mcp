<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Composer\InstalledVersions;
use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Minimal PSR-18 client on ext-curl, used for fetching client metadata documents.
 *
 * Unlike a discovered client it has a hard total timeout (DNS, connect, TLS, headers and body together),
 * never follows redirects (a 3xx comes back as is), is https-only with TLS verification, and aborts the
 * transfer once more than `$maxBytes` bytes were received, so an oversized or endless body is never buffered.
 * Only GET is supported. (The class name is historical: it no longer uses PHP streams.)
 *
 * `$allowInsecureLoopbackForTests` exists only so the functional test can talk to a local `php -S` server;
 * production code never sets it. TLS itself cannot be tested locally.
 */
final class BoundedStreamHttpClient implements ClientInterface
{
    public const PACKAGE_NAME = 'upassist/neos-mcp';
    public const USER_AGENT_PRODUCT = 'UpAssist.Neos.Mcp';

    private ResponseFactoryInterface $responseFactory;
    private StreamFactoryInterface $streamFactory;

    public function __construct(
        private readonly float $timeoutSeconds = 5.0,
        private readonly int $maxBytes = 65536,
        ?ResponseFactoryInterface $responseFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        private readonly bool $allowInsecureLoopbackForTests = false,
    ) {
        $this->responseFactory = $responseFactory ?? Psr17FactoryDiscovery::findResponseFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    /**
     * `UpAssist.Neos.Mcp/<installed version>`: identifies the fetches to the hosts we fetch from (CIMD, diagnostics).
     */
    public static function userAgent(): string
    {
        $version = null;
        if (class_exists(InstalledVersions::class)) {
            try {
                $version = InstalledVersions::isInstalled(self::PACKAGE_NAME) ? InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) : null;
            } catch (\OutOfBoundsException) {
                $version = null;
            }
        }
        $version = is_string($version) ? preg_replace('/[^A-Za-z0-9.+_-]/', '', $version) : '';
        return self::USER_AGENT_PRODUCT . '/' . ($version !== '' && $version !== null ? $version : 'unknown');
    }

    /**
     * Protocols curl may use (and follow, although redirects are never followed): https only, http as well for the
     * test server. The *_STR options where this curl has them (CURLOPT_PROTOCOLS is deprecated since curl 7.85).
     *
     * @return array<int, mixed>
     */
    public static function protocolOptions(bool $allowHttp): array
    {
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $protocols = $allowHttp ? 'http,https' : 'https';
            return [constant('CURLOPT_PROTOCOLS_STR') => $protocols, constant('CURLOPT_REDIR_PROTOCOLS_STR') => $protocols];
        }
        $protocols = $allowHttp ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS;
        return [CURLOPT_PROTOCOLS => $protocols, CURLOPT_REDIR_PROTOCOLS => $protocols];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        $scheme = $uri->getScheme();
        $insecureOk = $this->allowInsecureLoopbackForTests && $scheme === 'http' && $uri->getHost() === '127.0.0.1';
        if ($request->getMethod() !== 'GET' || ($scheme !== 'https' && !$insecureOk)) {
            throw new ClientMetadataFetchFailed('Only GET over https is supported');
        }
        if (!function_exists('curl_init')) {
            throw new ClientMetadataFetchFailed('ext-curl is required');
        }

        if (!$request->hasHeader('User-Agent')) {
            $request = $request->withHeader('User-Agent', self::userAgent());
        }
        $requestHeaders = [];
        foreach ($request->getHeaders() as $name => $values) {
            $requestHeaders[] = $name . ': ' . implode(', ', $values);
        }

        $statusCode = 0;
        $responseHeaders = [];
        $body = '';
        $maxBytes = $this->maxBytes;
        $timeoutMs = max(1, (int)round($this->timeoutSeconds * 1000));

        $curl = curl_init((string)$uri);
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$statusCode, &$responseHeaders): int {
                $length = strlen($line);
                $trimmed = rtrim($line, "\r\n");
                if ($trimmed === '') {
                    return $length;
                }
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $trimmed, $m) === 1) {
                    // a new status line (e.g. 100 Continue) starts a fresh header block
                    $statusCode = (int)$m[1];
                    $responseHeaders = [];
                } elseif ($trimmed[0] === ' ' || $trimmed[0] === "\t") {
                    // obsolete line folding: ignored
                } elseif (preg_match('/^([!#$%&\'*+.^_`|~0-9A-Za-z-]+):(.*)$/', $trimmed, $m) === 1) {
                    $responseHeaders[] = [$m[1], trim($m[2], " \t")];
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                // returning less than the chunk length aborts the transfer
                return strlen($body) > $maxBytes ? 0 : strlen($chunk);
            },
        ] + self::protocolOptions($insecureOk));

        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        // no curl_close(): a no-op since PHP 8.0 and deprecated in 8.5; the handle is freed when it goes out of scope
        unset($curl);

        $tooLarge = strlen($body) > $maxBytes;
        if ($ok === false && !$tooLarge) {
            throw new ClientMetadataFetchFailed('Could not fetch ' . $uri->getHost() . ' (curl error ' . $errno . ')');
        }
        if ($statusCode < 100 || $statusCode > 599) {
            throw new ClientMetadataFetchFailed('Invalid response from ' . $uri->getHost());
        }

        try {
            $response = $this->responseFactory->createResponse($statusCode);
            foreach ($responseHeaders as [$name, $value]) {
                $response = $response->withAddedHeader($name, $value);
            }
            // when too large the body holds more than $maxBytes: the caller treats that as "too large"
            return $response->withBody($this->streamFactory->createStream($body));
        } catch (\InvalidArgumentException) {
            throw new ClientMetadataFetchFailed('Invalid response headers from ' . $uri->getHost());
        }
    }
}
