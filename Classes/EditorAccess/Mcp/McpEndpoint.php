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
use Psr\Http\Server\MiddlewareInterface;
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
 * Every refusal (403 of the DNS-rebinding protection, 400/401/403 of the challenge) writes one INFO line starting with
 * "Editor access:" to the system log: the reason category, and for a Host or Origin refusal those two headers
 * (sanitized, capped). Never the token, never any other header.
 *
 * @Flow\Scope("singleton")
 */
class McpEndpoint
{
    public const BACKEND_PROVIDER = 'Neos.Neos:Backend';
    public const SCOPES = ['neos:read', 'neos:write', 'neos:publish'];
    public const DEFAULT_SCOPES = ['neos:read'];
    public const CLAUDE_ORIGIN = 'https://claude.ai';

    /** At most this many characters of a header value go into a refusal log line. */
    public const LOG_VALUE_LENGTH = 100;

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
            if (!is_array($authorized)) {
                return $this->challengeResponse($request, $authorized);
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
                    $this->loggingRefusals(new DnsRebindingProtectionMiddleware([$this->resourceHost()], $this->allowedOrigins(), $factory, $factory)),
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
        return $this->guarded(fn (): ResponseInterface => $this->challengeResponse($request, null));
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
     * The EditorContext and the session principal (the account and the client), or the reason category (for the log)
     * when the token, the Flow account and the role do not all agree.
     *
     * @return array{EditorContext, string}|string
     */
    private function authorize(ServerRequestInterface $request, Account $account): array|string
    {
        $bearer = self::bearer($request);
        if ($bearer === null) {
            return 'no_token';
        }
        if ($account->getAuthenticationProviderName() !== self::BACKEND_PROVIDER) {
            return 'not_a_backend_account';
        }
        $result = $this->tokenValidator->validate($bearer);
        $accessToken = $result->getAccessToken();
        if (!$result->isAllowed() || $accessToken === null) {
            return 'invalid_token';
        }
        // the token the SDK will see must be the one Flow authenticated, for an account that has the role
        if ($accessToken->getSubject() !== $account->getAccountIdentifier()) {
            return 'subject_mismatch';
        }
        if (!$this->editorAccessPermission->isGrantedTo($account)) {
            return 'no_access';
        }
        $user = $this->partyService->getAssignedPartyOfAccount($account);
        if (!$user instanceof User) {
            return 'not_a_neos_user';
        }
        $principal = serialize([
            self::BACKEND_PROVIDER,
            (string)$this->persistenceManager->getIdentifierByObject($account),
            $accessToken->getClientId(),
        ]);
        return [new EditorContext($account, $user, $accessToken->getScopes()), $principal];
    }

    /**
     * @param string|null $reason Why handle() refused the request (null: Flow did, before the action)
     */
    private function challengeResponse(ServerRequestInterface $request, ?string $reason): ResponseInterface
    {
        $factory = new HttpFactory();
        $metadata = $this->metadata();
        // the validator's verdict, for the log line (its error description is the verifier's reason category)
        $validator = new class($this->tokenValidator) implements AuthorizationTokenValidatorInterface {
            public ?AuthorizationResult $result = null;

            public function __construct(private AuthorizationTokenValidatorInterface $validator)
            {
            }

            public function validate(string $accessToken): AuthorizationResult
            {
                return $this->result = $this->validator->validate($accessToken);
            }
        };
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
        $response = (new AuthorizationMiddleware($validator, $metadata, null, $factory, $factory))->process($request, $denyAll);

        $result = $validator->result;
        $category = match (true) {
            // no Bearer credential, or a malformed one: the SDK never asked the validator
            $result === null => $response->getStatusCode() === 400 ? 'malformed_token' : 'no_token',
            !$result->isAllowed() => ($result->getError() ?? 'refused') . ' (' . ($result->getErrorDescription() ?? 'no reason') . ')',
            default => $reason === null || $reason === 'invalid_token' ? 'no_access' : $reason,
        };
        $this->logRefusal($response->getStatusCode(), $category);
        return $response;
    }

    /**
     * The middleware, which logs every request it answers itself (a refusal) instead of passing it on.
     */
    private function loggingRefusals(MiddlewareInterface $middleware): MiddlewareInterface
    {
        $log = function (ServerRequestInterface $request, ResponseInterface $response): void {
            // the SDK's refusal says which header it refused; read the body and hand it on rewound
            $body = $response->getBody();
            $category = str_contains((string)$body, 'Origin') ? 'invalid_origin' : 'invalid_host';
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $this->logRefusal($response->getStatusCode(), $category, [
                'Host' => $request->getHeaderLine('Host'),
                'Origin' => $request->hasHeader('Origin') ? $request->getHeaderLine('Origin') : null,
            ]);
        };
        return new class($middleware, $log) implements MiddlewareInterface {
            public function __construct(private MiddlewareInterface $middleware, private \Closure $log)
            {
            }

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $probe = new class($handler) implements RequestHandlerInterface {
                    public bool $reached = false;

                    public function __construct(private RequestHandlerInterface $handler)
                    {
                    }

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        $this->reached = true;
                        return $this->handler->handle($request);
                    }
                };
                $response = $this->middleware->process($request, $probe);
                if (!$probe->reached) {
                    ($this->log)($request, $response);
                }
                return $response;
            }
        };
    }

    /**
     * One INFO line per refused request. Only the given header values are logged, sanitized and capped; never a token.
     *
     * @param array<string, string|null> $headers
     */
    private function logRefusal(int $status, string $category, array $headers = []): void
    {
        $line = sprintf('Editor access: MCP request refused with %d, reason: %s', $status, $category);
        foreach ($headers as $name => $value) {
            $line .= sprintf(', %s: %s', $name, $value === null ? '(none)' : '"' . self::sanitizeForLog($value) . '"');
        }
        $this->logger->info($line);
    }

    /**
     * Printable ASCII only (anything else, quotes and backslashes become "?"), at most LOG_VALUE_LENGTH characters.
     */
    private static function sanitizeForLog(string $value): string
    {
        $value = (string)preg_replace('/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '?', $value);
        return strlen($value) > self::LOG_VALUE_LENGTH ? substr($value, 0, self::LOG_VALUE_LENGTH) . '...' : $value;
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
            $this->configuration->assertReady();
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
