<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Mcp\Server\Authorization\AccessToken;
use Mcp\Server\Transport\Http\Middleware\AuthorizationMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtectedResourceMetadataMiddleware;
use Mcp\Server\Transport\Http\OAuth\AuthorizationResult;
use Mcp\Server\Transport\Http\OAuth\AuthorizationTokenValidatorInterface;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadata;
use Mcp\Server\Transport\Http\OAuth\ProtectedResourceMetadataHandler;
use Mcp\Server\Transport\Http\OAuth\ScopePolicy;
use Mcp\Server\Transport\StreamableHttpTransport;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Account;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Service\PartyService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;

/**
 * The MCP server endpoint of Editor access as a PSR-7 handler: the only place where the HTTP side of mcp/sdk is used.
 *
 * Every request is checked twice, independently:
 * 1. by Flow: the provider UpAssist.Neos.Mcp:EditorAccess authenticates the Bearer token as the editor's own
 *    Neos.Neos:Backend account, and the policy only lets accounts with the role UpAssist.Neos.Mcp:EditorAccess reach
 *    the action. Anything else never gets here: Flow calls the entry point, which answers with challenge().
 * 2. by the SDK: AuthorizationMiddleware validates the same token again (TokenValidator), before the transport reads
 *    a single message. Without a valid token the SDK answers 401 with the resource_metadata challenge.
 * In between, handle() checks that the token, the Flow account and the role agree, and builds the EditorContext.
 *
 * Disabled: 404. Misconfigured: 503 JSON. Never a 500 for either.
 *
 * @Flow\Scope("singleton")
 */
class McpEndpoint
{
    public const BACKEND_PROVIDER = 'Neos.Neos:Backend';
    public const SCOPES = ['neos:read', 'neos:write', 'neos:publish'];
    public const DEFAULT_SCOPES = ['neos:read'];
    public const CLAUDE_ORIGIN = 'https://claude.ai';

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * Passed to the SDK, which type-checks it: no lazy proxy.
     *
     * @Flow\Inject(lazy=false)
     * @var TokenValidator
     */
    protected $tokenValidator;

    /**
     * @Flow\Inject
     * @var EditorAccessPermission
     */
    protected $editorAccessPermission;

    /**
     * @Flow\Inject
     * @var McpServerFactory
     */
    protected $serverFactory;

    /**
     * @Flow\Inject
     * @var ToolRegistry
     */
    protected $toolRegistry;

    /**
     * @Flow\Inject
     * @var PartyService
     */
    protected $partyService;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger", lazy=false)
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * POST/GET/DELETE /neos/mcp/server, for the account the Flow provider authenticated (null: none).
     */
    public function handle(ServerRequestInterface $request, ?Account $account): ResponseInterface
    {
        return $this->guarded(function () use ($request, $account): ResponseInterface {
            $authorized = $account !== null ? $this->authorize($request, $account) : null;
            if ($authorized === null) {
                return $this->challengeResponse($request);
            }
            [$context, $principal] = $authorized;

            $factory = new HttpFactory();
            $metadata = $this->metadata();
            $transport = new StreamableHttpTransport(
                // the session is bound to this account (and client): another account's token cannot use or end it
                $request->withAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal),
                $factory,
                $factory,
                $this->logger,
                [
                    // MCP Streamable HTTP: servers MUST validate Origin (browsers). Host must be the host of the resource
                    // URL: the SDK also accepts an Origin equal to the request's own origin, which is then that host
                    // only. No Origin header: passes (Claude calls server to server).
                    new DnsRebindingProtectionMiddleware([$this->resourceHost()], $this->allowedOrigins(), $factory, $factory),
                    new ProtectedResourceMetadataMiddleware($metadata, $factory, $factory),
                    new AuthorizationMiddleware($this->tokenValidator, $metadata, $this->scopePolicy(), $factory, $factory, logger: $this->logger),
                ],
            );
            return $this->serverFactory->create($context)->run($transport);
        });
    }

    /**
     * What a request that may not reach the MCP server gets: the SDK's answer for its Authorization header.
     * No or another credential: 401 with the resource_metadata challenge (Claude starts OAuth only on that). Invalid,
     * expired or revoked token: 401 invalid_token. Account without the role (or no longer active): 403.
     */
    public function challenge(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guarded(fn (): ResponseInterface => $this->challengeResponse($request));
    }

    /**
     * Protected Resource Metadata (RFC 9728), at both well-known paths. Everything comes from the configuration.
     */
    public function protectedResourceMetadata(ServerRequestInterface $request): ResponseInterface
    {
        return $this->guarded(function () use ($request): ResponseInterface {
            $factory = new HttpFactory();
            return (new ProtectedResourceMetadataHandler($this->metadata(), $factory, $factory))->handle($request);
        });
    }

    /**
     * The EditorContext and the session principal (the account and the client), or null when the token, the Flow
     * account and the role do not all agree.
     *
     * @return array{EditorContext, string}|null
     */
    private function authorize(ServerRequestInterface $request, Account $account): ?array
    {
        $bearer = self::bearer($request);
        if ($bearer === null || $account->getAuthenticationProviderName() !== self::BACKEND_PROVIDER) {
            return null;
        }
        $result = $this->tokenValidator->validate($bearer);
        $accessToken = $result->getAccessToken();
        if (!$result->isAllowed() || $accessToken === null) {
            return null;
        }
        // the token the SDK will see must be the one Flow authenticated, for an account that has the role
        if ($accessToken->getSubject() !== $account->getAccountIdentifier() || !$this->editorAccessPermission->isGrantedTo($account)) {
            return null;
        }
        $user = $this->partyService->getAssignedPartyOfAccount($account);
        if (!$user instanceof User) {
            return null;
        }
        $principal = serialize([
            self::BACKEND_PROVIDER,
            (string)$this->persistenceManager->getIdentifierByObject($account),
            $accessToken->getClientId(),
        ]);
        return [new EditorContext($account, $user, $accessToken->getScopes()), $principal];
    }

    private function challengeResponse(ServerRequestInterface $request): ResponseInterface
    {
        $factory = new HttpFactory();
        $metadata = $this->metadata();
        // The validator decides. Should it allow the token after all (Flow and SDK disagree, e.g. the role was just
        // granted), the request still does not reach the server: 403, and the client may try again.
        $forbidden = new AuthorizationMiddleware(new class implements AuthorizationTokenValidatorInterface {
            public function validate(string $accessToken): AuthorizationResult
            {
                return AuthorizationResult::forbidden('insufficient_scope', 'no access', McpEndpoint::DEFAULT_SCOPES);
            }
        }, $metadata, null, $factory, $factory);
        $unreachable = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(500);
            }
        };
        $denyAll = new class($forbidden, $unreachable) implements RequestHandlerInterface {
            public function __construct(private AuthorizationMiddleware $forbidden, private RequestHandlerInterface $unreachable)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->forbidden->process($request, $this->unreachable);
            }
        };
        return (new AuthorizationMiddleware($this->tokenValidator, $metadata, null, $factory, $factory))->process($request, $denyAll);
    }

    /**
     * @param \Closure(): ResponseInterface $callback
     */
    private function guarded(\Closure $callback): ResponseInterface
    {
        if (!$this->configuration->isEnabled()) {
            return new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], 'Not Found');
        }
        try {
            $this->configuration->assertComplete();
            return $callback();
        } catch (EditorAccessMisconfigured $exception) {
            return new Response(503, ['Content-Type' => 'application/json'], json_encode([
                'error' => 'editor_access_misconfigured',
                'missing' => $exception->getMissingKeys(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    private function metadata(): ProtectedResourceMetadata
    {
        return new ProtectedResourceMetadata(
            resource: $this->configuration->resourceUrl(),
            authorizationServers: [$this->configuration->issuer()],
            scopesSupported: self::SCOPES,
        );
    }

    /**
     * Browser origins that may call the endpoint: the origin of the resource URL and claude.ai. Requests without an
     * Origin header (Claude calls server to server) are not affected.
     *
     * @return list<string>
     */
    private function allowedOrigins(): array
    {
        $parts = parse_url($this->configuration->resourceUrl());
        $origin = strtolower(($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return array_values(array_unique([$origin, self::CLAUDE_ORIGIN]));
    }

    /**
     * The host of the resource URL as the SDK compares Host headers (lower case, IPv6 in brackets, no port).
     */
    private function resourceHost(): string
    {
        return strtolower((string)parse_url($this->configuration->resourceUrl(), PHP_URL_HOST));
    }

    private function scopePolicy(): ScopePolicy
    {
        return new ScopePolicy(default: self::DEFAULT_SCOPES, tools: $this->toolRegistry->requiredScopes());
    }

    /**
     * The token of an `Authorization: Bearer` header, as AuthorizationMiddleware reads it. No X-MCP-Token fallback.
     */
    private static function bearer(ServerRequestInterface $request): ?string
    {
        if (!preg_match('/^Bearer +([A-Za-z0-9\-._~+\/]+=*) *$/i', $request->getHeaderLine('Authorization'), $matches)) {
            return null;
        }
        return $matches[1];
    }
}
