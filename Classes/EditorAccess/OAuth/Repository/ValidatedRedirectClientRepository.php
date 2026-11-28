<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository;

use Neos\Flow\Annotations as Flow;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\RedirectUriPolicy;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\UnknownClient;

/**
 * The client repository league sees for one authorization request: it knows exactly one client, whose only redirect
 * URI is the requested one, and it can only be built after RedirectUriPolicy::matchesRegistered() accepted that URI.
 *
 * Why: the metadata documents register portless loopback URIs (http://localhost/callback) and the request carries a
 * port (RFC 8252 section 7.3). league's RedirectUriValidator ignores the port only for 127.0.0.1 and [::1], so it would
 * reject http://localhost:54321/callback. Our policy decides; league's own check then compares against the one URI we
 * accepted, so it can only agree or reject, and it is never the only check.
 * Not proxied: its named constructors do `new self()`, and Flow 8.3's proxy subclass of a final class would make
 * that yield the unproxied parent, which then fails return and type hints.
 *
 * @Flow\Proxy(false)
 */
final class ValidatedRedirectClientRepository implements ClientRepositoryInterface
{
    private function __construct(
        private readonly ClientRepositoryInterface $inner,
        private readonly ClientEntity $client,
    ) {
    }

    /**
     * @throws UnknownClient unknown client, or a redirect URI that does not match a registered one
     */
    public static function forRequest(
        ClientRepositoryInterface $inner,
        RedirectUriPolicy $redirectUriPolicy,
        string $clientId,
        string $requestedRedirectUri
    ): self {
        $client = $inner->getClientEntity($clientId);
        if ($client === null || $client->getIdentifier() !== $clientId) {
            throw new UnknownClient('Unknown client');
        }
        $registered = $client->getRedirectUri();
        $registered = is_array($registered) ? array_values(array_filter($registered, 'is_string')) : [(string)$registered];
        if (!$redirectUriPolicy->matchesRegistered($requestedRedirectUri, $registered)) {
            throw new UnknownClient('redirect_uri does not match a registered redirect URI');
        }
        return new self($inner, new ClientEntity($clientId, $client->getName(), [$requestedRedirectUri]));
    }

    public function client(): ClientEntity
    {
        return $this->client;
    }

    public function redirectUri(): string
    {
        return $this->client->getRedirectUri()[0];
    }

    /**
     * @param string $clientIdentifier
     */
    public function getClientEntity($clientIdentifier): ?ClientEntityInterface
    {
        return $clientIdentifier === $this->client->getIdentifier() ? $this->client : null;
    }

    /**
     * @param string $clientIdentifier
     * @param string|null $clientSecret
     * @param string|null $grantType
     */
    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        return $clientIdentifier === $this->client->getIdentifier()
            && $this->inner->validateClient($clientIdentifier, $clientSecret, $grantType);
    }
}
