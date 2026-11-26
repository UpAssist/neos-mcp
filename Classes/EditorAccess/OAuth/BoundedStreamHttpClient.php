<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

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

        $requestHeaders = [];
        foreach ($request->getHeaders() as $name => $values) {
            $requestHeaders[] = $name . ': ' . implode(', ', $values);
        }

        $statusCode = 0;
        $responseHeaders = [];
        $body = '';
        $maxBytes = $this->maxBytes;
        $timeoutMs = max(1, (int)round($this->timeoutSeconds * 1000));
        $protocols = $insecureOk ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS;

        $curl = curl_init((string)$uri);
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_REDIR_PROTOCOLS => $protocols,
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
        ]);

        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        curl_close($curl);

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
