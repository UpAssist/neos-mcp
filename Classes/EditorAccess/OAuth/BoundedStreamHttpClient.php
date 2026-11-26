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
 * Minimal PSR-18 client on PHP streams, used for fetching client metadata documents.
 *
 * Unlike a discovered client it has a hard total timeout, never follows redirects (a 3xx comes back as is),
 * verifies TLS, and stops reading after `$maxBytes + 1` bytes, so an oversized or endless body
 * is never buffered. Only GET over http(s) is supported.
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
    ) {
        $this->responseFactory = $responseFactory ?? Psr17FactoryDiscovery::findResponseFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $uri = $request->getUri();
        if ($request->getMethod() !== 'GET' || !in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw new ClientMetadataFetchFailed('Only GET over http(s) is supported');
        }

        $headers = ['Connection: close'];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'timeout' => $this->timeoutSeconds,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'protocol_version' => 1.1,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $deadline = microtime(true) + $this->timeoutSeconds;
        $handle = @fopen((string)$uri, 'rb', false, $context);
        if ($handle === false) {
            throw new ClientMetadataFetchFailed('Could not fetch ' . $uri->getHost());
        }

        try {
            $responseHeaders = function_exists('http_get_last_response_headers')
                ? http_get_last_response_headers()
                : ($http_response_header ?? null);
            stream_set_timeout($handle, max(1, (int)ceil($this->timeoutSeconds)));

            $body = '';
            while (strlen($body) <= $this->maxBytes && !feof($handle)) {
                if (microtime(true) > $deadline) {
                    throw new ClientMetadataFetchFailed('Timed out fetching ' . $uri->getHost());
                }
                $chunk = fread($handle, 8192);
                if ($chunk === false || (stream_get_meta_data($handle)['timed_out'] ?? false)) {
                    throw new ClientMetadataFetchFailed('Timed out fetching ' . $uri->getHost());
                }
                $body .= $chunk;
            }
        } finally {
            fclose($handle);
        }

        if (!is_array($responseHeaders) || !isset($responseHeaders[0])
            || preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0], $status) !== 1
        ) {
            throw new ClientMetadataFetchFailed('Invalid response from ' . $uri->getHost());
        }

        $response = $this->responseFactory->createResponse((int)$status[1]);
        foreach (array_slice($responseHeaders, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $response = $response->withAddedHeader(trim($name), trim($value));
            }
        }
        // may be longer than $maxBytes by up to one chunk: the caller treats that as "too large"
        return $response->withBody($this->streamFactory->createStream($body));
    }
}
