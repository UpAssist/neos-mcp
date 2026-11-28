<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Http\Discovery\Psr17FactoryDiscovery;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Log\Utility\LogEnvironment;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;

/**
 * Resolves a client_id (a Client ID Metadata Document URL) to a client.
 *
 * Only https URLs on an allowed host are fetched (with the User-Agent of BoundedStreamHttpClient). Only validated
 * documents are cached, with only the redirect URIs this site allows.
 *
 * @Flow\Scope("singleton")
 */
class ClientMetadataResolver
{
    public const MAX_DOCUMENT_BYTES = 65536;
    private const FETCH_TIMEOUT_SECONDS = 5;

    /**
     * @var FrontendInterface|null
     */
    protected $cache;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger", lazy=false)
     * @var LoggerInterface|null
     */
    protected $logger;

    private ?ClientInterface $httpClient = null;
    private ?RequestFactoryInterface $requestFactory = null;

    public function __construct(
        private readonly EditorAccessConfiguration $configuration,
        private readonly RedirectUriPolicy $redirectUriPolicy,
    ) {
    }

    public function setHttpClient(ClientInterface $httpClient): void
    {
        $this->httpClient = $httpClient;
    }

    public function setRequestFactory(RequestFactoryInterface $requestFactory): void
    {
        $this->requestFactory = $requestFactory;
    }

    public function setCache(FrontendInterface $cache): void
    {
        $this->cache = $cache;
    }

    /**
     * Every rejection is logged (warning) with the host of the client_id and the reason: without that, a client that
     * cannot connect leaves no trace. Never the document itself.
     *
     * @throws UnknownClient
     */
    public function resolve(string $clientId): ClientEntity
    {
        try {
            return $this->resolveUnlogged($clientId);
        } catch (UnknownClient $exception) {
            $previous = $exception->getPrevious();
            $this->logger?->warning(sprintf(
                'Editor access: client rejected (client_id host %s): %s%s',
                self::hostForLog($clientId),
                $exception->getMessage(),
                $previous !== null ? ' (' . $previous->getMessage() . ')' : ''
            ), LogEnvironment::fromMethodName(__METHOD__));
            throw $exception;
        }
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * @throws UnknownClient
     */
    private function resolveUnlogged(string $clientId): ClientEntity
    {
        $host = $this->assertAllowedClientId($clientId);
        $cacheKey = 'cimd_' . sha1($clientId);

        $cached = $this->cache?->get($cacheKey);
        if (is_array($cached)) {
            $client = $this->buildClient($clientId, $host, $cached);
            if ($client !== null) {
                return $client;
            }
        }

        $document = $this->fetch($clientId);
        if (($document['client_id'] ?? null) !== $clientId) {
            throw new UnknownClient('client_id in the metadata document does not match its URL');
        }
        $client = $this->buildClient($clientId, $host, $document);
        if ($client === null) {
            throw new UnknownClient('Invalid client metadata document: redirect_uris is missing, empty, or has no redirect URI this site allows');
        }

        $this->cache?->set($cacheKey, [
            'client_id' => $clientId,
            'client_name' => $client->getName(),
            'redirect_uris' => $client->getRedirectUri(),
        ]);
        return $client;
    }

    /**
     * The name of a client from the cache of already validated documents, or null. Never fetches anything: for lists
     * in the backend, where a slow or failing remote host must not hold up the page.
     */
    public function cachedClientName(string $clientId): ?string
    {
        $cached = $this->cache?->get('cimd_' . sha1($clientId));
        $name = is_array($cached) ? ($cached['client_name'] ?? null) : null;
        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * The host of a client_id for the log: printable, at most 255 characters, '(none)' when there is none.
     */
    private static function hostForLog(string $clientId): string
    {
        $host = preg_match('/\A[\x21-\x7e]+\z/', $clientId) === 1 ? parse_url($clientId, PHP_URL_HOST) : null;
        return is_string($host) && $host !== '' ? substr($host, 0, 255) : '(none)';
    }

    /**
     * @return string the (lowercase) host
     * @throws UnknownClient
     */
    private function assertAllowedClientId(string $clientId): string
    {
        // printable ASCII only: no whitespace, control characters or multibyte tricks
        if ($clientId === '' || preg_match('/\A[\x21-\x7e]+\z/', $clientId) !== 1) {
            throw new UnknownClient('Unknown client');
        }
        $parts = parse_url($clientId);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $path = is_array($parts) ? ($parts['path'] ?? '') : '';
        if (!is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment'])
            || $path === '' || $path === '/'
            || str_contains($clientId, '#') || str_contains($clientId, '?') || str_contains($clientId, '\\')
            || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1
        ) {
            throw new UnknownClient('Unknown client');
        }

        $allowed = array_map('strtolower', $this->configuration->allowedClientMetadataHosts());
        if (!in_array(strtolower($host), $allowed, true)) {
            throw new UnknownClient('Client metadata host is not allowed');
        }
        return strtolower($host);
    }

    /**
     * @return array<string, mixed>
     * @throws UnknownClient
     */
    private function fetch(string $clientId): array
    {
        $httpClient = $this->httpClient ??= new BoundedStreamHttpClient(
            (float)self::FETCH_TIMEOUT_SECONDS,
            self::MAX_DOCUMENT_BYTES
        );
        $requestFactory = $this->requestFactory ??= Psr17FactoryDiscovery::findRequestFactory();

        try {
            $response = $httpClient->sendRequest(
                $requestFactory->createRequest('GET', $clientId)->withHeader('Accept', 'application/json')
            );
        } catch (ClientExceptionInterface $exception) {
            throw new UnknownClient('Could not fetch the client metadata document', 0, $exception);
        }

        // redirects are never followed: a 3xx is a failure, as is anything but 200
        if ($response->getStatusCode() !== 200) {
            throw new UnknownClient(sprintf('Client metadata document is not available (HTTP %d)', $response->getStatusCode()));
        }
        $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        if ($mediaType !== 'application/json') {
            throw new UnknownClient('Client metadata document is not JSON');
        }

        $declaredLength = $response->getHeaderLine('Content-Length');
        if ($declaredLength !== '' && (int)$declaredLength > self::MAX_DOCUMENT_BYTES) {
            throw new UnknownClient('Client metadata document is too large');
        }

        // the cap is enforced on the bytes actually read, whatever the headers claim
        $stream = $response->getBody();
        $body = '';
        while (!$stream->eof()) {
            $body .= $stream->read(8192);
            if (strlen($body) > self::MAX_DOCUMENT_BYTES) {
                throw new UnknownClient('Client metadata document is too large');
            }
        }

        try {
            $document = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new UnknownClient('Client metadata document is not valid JSON');
        }
        if (!is_array($document) || array_is_list($document)) {
            throw new UnknownClient('Client metadata document is not a JSON object');
        }
        return $document;
    }

    /**
     * @param array<mixed> $document
     */
    private function buildClient(string $clientId, string $host, array $document): ?ClientEntity
    {
        if (($document['client_id'] ?? null) !== $clientId) {
            return null;
        }
        $redirectUris = $document['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris)) {
            return null;
        }
        // Only the entries this site allows are kept (a client may list callbacks for other servers or future
        // versions); the client is rejected only when none remain. The requested redirect_uri must still match one
        // of the kept entries (RedirectUriPolicy::matchesRegistered).
        $redirectUris = array_values(array_filter(
            $redirectUris,
            fn (mixed $uri): bool => is_string($uri) && $this->redirectUriPolicy->isAllowed($uri)
        ));
        if ($redirectUris === []) {
            return null;
        }
        $name = $document['client_name'] ?? null;
        if (is_string($name)) {
            // shown on the consent screen: no control characters, at most 100 characters
            $name = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name));
            $name = mb_substr($name, 0, 100);
        }
        $name = is_string($name) && trim($name) !== '' ? trim($name) : $host;

        return new ClientEntity($clientId, $name, $redirectUris);
    }
}
