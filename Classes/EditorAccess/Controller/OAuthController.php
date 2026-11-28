<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Controller;

use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Locale;
use Neos\Flow\I18n\Service as I18nService;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Session\SessionInterface;
use Neos\Flow\Session\SessionManagerInterface;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Service\PartyService;
use Neos\Flow\Log\Utility\LogEnvironment;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\AuthorizationServerFactory;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\UserEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\RedirectUriPolicy;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\TokenRevoker;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ClientRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ValidatedRedirectClientRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\UnknownClient;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;

/**
 * Authorization server endpoints of Editor access: metadata (RFC 8414), authorize and consent, token and revoke
 * (RFC 7009).
 *
 * Security design:
 * - authorizeAction/consentAction are covered by two privilege targets (Policy.yaml). `EditorAccessLogin` (granted to
 *   Neos.Flow:AuthenticatedUser) makes Flow authenticate the Neos backend session and sends anyone who is not logged
 *   in to the Neos login, which returns to the intercepted authorize URL. `EditorAccess` (granted only to the role
 *   UpAssist.Neos.Mcp:EditorAccess) is checked here explicitly for the Neos.Neos:Backend account, so that a logged-in
 *   user without the role gets the no-access page (403) and never a code.
 * - The redirect_uri is verified by RedirectUriPolicy::matchesRegistered() before league sees the request; until then
 *   errors are rendered (400) and never redirected (RFC 6749 section 4.1.2.1).
 * - The validated request waits in the session until the consent POST, which needs Flow's CSRF token and the id of
 *   that pending authorization. The pending authorization is removed on the first POST, whatever its outcome.
 * - token and revoke are public (EditorAccessPublic, Neos.Flow:Everybody), without CSRF token and without session:
 *   Claude calls them server to server. The authorization code itself (with PKCE) or the token is the credential.
 * - Everything the authorize endpoint answers is no-store and may not be framed; token responses are no-store too.
 */
class OAuthController extends ActionController
{
    public const PENDING_AUTHORIZATION_SESSION_KEY = 'UpAssist.Neos.Mcp.pendingAuthorization';
    public const EDITOR_ACCESS_PRIVILEGE_TARGET = EditorAccessPermission::PRIVILEGE_TARGET;
    public const BACKEND_PROVIDER = 'Neos.Neos:Backend';
    public const SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    /**
     * Same lifetime as the authorization code.
     */
    private const PENDING_LIFETIME_SECONDS = 600;

    private const HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';
    private const TEMPLATE_PATH = 'resource://UpAssist.Neos.Mcp/Private/Templates/EditorAccess/OAuth/';

    /**
     * Flow answers 406 when the Accept header names none of these. Claude sends `Accept: application/json` to metadata
     * and token endpoints, a browser `text/html,...` to authorize and consent.
     *
     * @var list<string>
     */
    protected $supportedMediaTypes = ['application/json', 'text/html'];

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $editorAccessConfiguration;

    /**
     * @Flow\Inject
     * @var AuthorizationServerFactory
     */
    protected $authorizationServerFactory;

    /**
     * @Flow\Inject(lazy=false)
     * @var ClientRepository
     */
    protected $clientRepository;

    /**
     * @Flow\Inject
     * @var RedirectUriPolicy
     */
    protected $redirectUriPolicy;

    /**
     * @Flow\Inject
     * @var TokenRevoker
     */
    protected $tokenRevoker;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var EditorAccessPermission
     */
    protected $editorAccessPermission;

    /**
     * @Flow\Inject
     * @var SessionManagerInterface
     */
    protected $sessionManager;

    /**
     * @Flow\Inject
     * @var SiteRepository
     */
    protected $siteRepository;

    /**
     * @Flow\Inject
     * @var PartyService
     */
    protected $partyService;

    /**
     * @Flow\Inject
     * @var I18nService
     */
    protected $i18nService;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger")
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @Flow\InjectConfiguration(path="userInterface.defaultLanguage", package="Neos.Neos")
     * @var string|null
     */
    protected $defaultInterfaceLanguage;

    /**
     * Disabled: 404. Misconfigured: 503 with the missing settings. EditorAccessAvailabilityMiddleware already answers
     * this right after routing; this is the fallback should the controller ever be reached another way.
     */
    protected function initializeAction(): void
    {
        if (!$this->editorAccessConfiguration->isEnabled()) {
            $this->response->setContentType('text/plain');
            $this->throwStatus(404);
        }
        try {
            $this->editorAccessConfiguration->assertReady();
        } catch (EditorAccessMisconfigured $exception) {
            $this->response->setContentType('application/json');
            $this->throwStatus(503, null, self::misconfiguredJson($exception));
        }
    }

    /**
     * Keys that turn out unusable while an action runs (the middleware and initializeAction check them first, so this
     * is the last line): 503, never a 500. The authorize/consent pages get an HTML page ($html), the endpoints Claude
     * calls server to server get JSON. Every action runs through here. Not an override of callActionMethod(): its
     * signature differs between Flow 8 and Flow 9. throwStatus() keeps the headers set on $this->response on both.
     *
     * @param \Closure(): string $action
     */
    private function guarded(\Closure $action, bool $html): string
    {
        try {
            return $action();
        } catch (EditorAccessMisconfigured $exception) {
            $this->logger->warning('Editor access: ' . $exception->getMessage(), LogEnvironment::fromMethodName(__METHOD__));
            if ($html) {
                $this->noStoreNoFrame();
                $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'Unavailable.html');
                $this->throwStatus(503, null, $this->renderHtml());
            }
            $this->response->setContentType('application/json');
            $this->response->setHttpHeader('Cache-Control', 'no-store');
            $this->throwStatus(503, null, self::misconfiguredJson($exception));
        }
    }

    public static function misconfiguredJson(EditorAccessMisconfigured $exception): string
    {
        return json_encode([
            'error' => 'editor_access_misconfigured',
            'missing' => $exception->getMissingKeys(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * GET /.well-known/oauth-authorization-server
     */
    public function metadataAction(): string
    {
        return $this->guarded(fn (): string => $this->metadata(), false);
    }

    private function metadata(): string
    {
        $issuer = $this->editorAccessConfiguration->issuer();
        $this->response->setContentType('application/json');
        return json_encode([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/neos/mcp/oauth/authorize',
            'token_endpoint' => $issuer . '/neos/mcp/oauth/token',
            'revocation_endpoint' => $issuer . '/neos/mcp/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'scopes_supported' => self::SCOPES,
            'authorization_response_iss_parameter_supported' => true,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * GET /neos/mcp/oauth/authorize (logged in to the Neos backend, see the policy)
     */
    public function authorizeAction(): string
    {
        return $this->guarded(fn (): string => $this->authorize(), true);
    }

    private function authorize(): string
    {
        $this->noStoreNoFrame();
        $account = $this->backendAccount();
        $this->useInterfaceLanguageOf($account);

        $query = $this->request->getHttpRequest()->getQueryParams();
        $clientId = $query['client_id'] ?? null;
        $redirectUri = $query['redirect_uri'] ?? null;
        $state = isset($query['state']) && is_string($query['state']) ? $query['state'] : null;
        if (!is_string($clientId) || $clientId === '' || !is_string($redirectUri) || $redirectUri === '') {
            return $this->renderError('authorize request without client_id or redirect_uri');
        }
        try {
            $clients = ValidatedRedirectClientRepository::forRequest($this->clientRepository, $this->redirectUriPolicy, $clientId, $redirectUri);
        } catch (UnknownClient $exception) {
            return $this->renderError('unknown client or redirect_uri not registered: ' . $exception->getMessage(), $clientId);
        }

        // Ruling "authenticated without role → NoAccess": before league looks at the rest of the request.
        if ($account === null || !$this->hasEditorAccess($account)) {
            return $this->renderNoAccess($clients->redirectUri(), $state, $clientId);
        }

        // From here on the redirect_uri is verified: errors go back to the client.
        try {
            $authorizationRequest = $this->authorizationServerFactory->create($clients)
                ->validateAuthorizationRequest($this->request->getHttpRequest());
        } catch (OAuthServerException $exception) {
            if ($exception->getErrorType() === 'invalid_client') {
                return $this->renderError('invalid_client from the authorization server: ' . $exception->getMessage(), $clientId);
            }
            $this->logInfo(sprintf('authorize request rejected with %s: %s', $exception->getErrorType(), $exception->getHint() ?? $exception->getMessage()), $clientId);
            $error = $exception->getErrorType() === 'unsupported_grant_type' ? 'unsupported_response_type' : $exception->getErrorType();
            $this->redirectToClient($clients->redirectUri(), [
                'error' => $error,
                'error_description' => $exception->getMessage(),
                'state' => $state,
            ]);
        }

        $pendingId = bin2hex(random_bytes(32));
        $this->session()->putData(self::PENDING_AUTHORIZATION_SESSION_KEY, [
            'id' => $pendingId,
            'accountIdentifier' => $account->getAccountIdentifier(),
            'createdAt' => time(),
            'authorizationRequest' => $authorizationRequest,
        ]);

        $client = $clients->client();
        $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'Consent.html');
        $this->view->assignMultiple([
            'userName' => $this->userName($account),
            'siteNames' => implode(', ', $this->siteNames()),
            'clientName' => $client->getName(),
            'clientHost' => (string)parse_url($client->getIdentifier(), PHP_URL_HOST),
            'pendingAuthorization' => $pendingId,
        ]);
        return $this->renderHtml();
    }

    /**
     * POST /neos/mcp/oauth/authorize (Flow's CSRF token is required, see the policy)
     */
    public function consentAction(string $pendingAuthorization = '', string $decision = ''): string
    {
        return $this->guarded(fn (): string => $this->consent($pendingAuthorization, $decision), true);
    }

    private function consent(string $pendingAuthorization, string $decision): string
    {
        $this->noStoreNoFrame();
        $account = $this->backendAccount();
        $this->useInterfaceLanguageOf($account);

        $session = $this->session();
        $pending = $session->hasKey(self::PENDING_AUTHORIZATION_SESSION_KEY) ? $session->getData(self::PENDING_AUTHORIZATION_SESSION_KEY) : null;
        // single-use: gone after the first POST, whatever the outcome
        $session->putData(self::PENDING_AUTHORIZATION_SESSION_KEY, null);

        if (!is_array($pending)
            || !is_string($pending['id'] ?? null)
            || $pendingAuthorization === ''
            || !hash_equals($pending['id'], $pendingAuthorization)
            || !($pending['authorizationRequest'] ?? null) instanceof AuthorizationRequest
            || $account === null
            || ($pending['accountIdentifier'] ?? null) !== $account->getAccountIdentifier()
            || !is_int($pending['createdAt'] ?? null)
            || time() - $pending['createdAt'] > self::PENDING_LIFETIME_SECONDS
        ) {
            return $this->renderError('consent without a matching, unexpired pending authorization of this account');
        }

        /** @var AuthorizationRequest $authorizationRequest */
        $authorizationRequest = $pending['authorizationRequest'];
        $redirectUri = $authorizationRequest->getRedirectUri();
        if (!is_string($redirectUri)) {
            return $this->renderError('pending authorization without a redirect_uri');
        }
        try {
            // verified again: the client's metadata may have changed since the GET
            $clients = ValidatedRedirectClientRepository::forRequest(
                $this->clientRepository,
                $this->redirectUriPolicy,
                $authorizationRequest->getClient()->getIdentifier(),
                $redirectUri
            );
        } catch (UnknownClient $exception) {
            return $this->renderError('client no longer valid at consent: ' . $exception->getMessage(), $authorizationRequest->getClient()->getIdentifier());
        }

        if (!$this->hasEditorAccess($account)) {
            return $this->renderNoAccess($clients->redirectUri(), $authorizationRequest->getState(), $authorizationRequest->getClient()->getIdentifier());
        }

        if ($decision === 'deny') {
            $this->redirectToClient($clients->redirectUri(), ['error' => 'access_denied', 'state' => $authorizationRequest->getState()]);
        }
        if ($decision !== 'allow') {
            return $this->renderError('consent without a decision');
        }

        $authorizationRequest->setClient($clients->client());
        $authorizationRequest->setUser(new UserEntity($account->getAccountIdentifier()));
        $authorizationRequest->setAuthorizationApproved(true);
        $response = $this->authorizationServerFactory->create($clients)
            ->completeAuthorizationRequest($authorizationRequest, new Response());
        $location = $response->getHeaderLine('Location');
        if (!str_starts_with($location, $clients->redirectUri() . '?')) {
            return $this->renderError('the authorization server redirected to another URI than the verified redirect_uri', $clients->client()->getIdentifier());
        }
        $this->redirectToUri($this->appendQuery($location, ['iss' => $this->editorAccessConfiguration->issuer()]), 0, 302);
    }

    /**
     * POST /neos/mcp/oauth/token (application/x-www-form-urlencoded): authorization_code (PKCE) and refresh_token.
     * Errors as JSON per RFC 6749 section 5.2; a bad code or refresh token is `invalid_grant` (InvalidGrantMapping).
     *
     * @Flow\SkipCsrfProtection
     */
    public function tokenAction(): string
    {
        return $this->guarded(fn (): string => $this->token(), false);
    }

    private function token(): string
    {
        $request = $this->request->getHttpRequest();
        $parameters = [];
        try {
            $parameters = $this->formParameters();
            $clients = null;
            if (($parameters['grant_type'] ?? null) === 'authorization_code') {
                $clients = $this->clientsForCodeExchange($parameters['client_id'] ?? '', $parameters['redirect_uri'] ?? '');
            }
            $response = $this->authorizationServerFactory->create($clients)->respondToAccessTokenRequest($request, new Response());
        } catch (OAuthServerException $exception) {
            $this->logInfo(sprintf(
                'token request (grant_type %s) failed with %s: %s',
                isset($parameters['grant_type']) ? substr(preg_replace('/[^a-z_]/', '', $parameters['grant_type']) ?? '', 0, 40) : 'none',
                $exception->getErrorType(),
                $exception->getHint() ?? $exception->getMessage()
            ), $parameters['client_id'] ?? null);
            $response = $exception->generateHttpResponse(new Response());
        }
        return $this->tokenEndpointResponse($response);
    }

    /**
     * POST /neos/mcp/oauth/revoke (RFC 7009): 200 for every token, known or not; token_type_hint is optional.
     *
     * @Flow\SkipCsrfProtection
     */
    public function revokeAction(): string
    {
        return $this->guarded(fn (): string => $this->revoke(), false);
    }

    private function revoke(): string
    {
        $parameters = [];
        try {
            $parameters = $this->formParameters();
            if (!isset($parameters['token'])) {
                throw OAuthServerException::invalidRequest('token');
            }
            $this->tokenRevoker->revoke($parameters['token'], $parameters['token_type_hint'] ?? null, $parameters['client_id'] ?? null);
        } catch (OAuthServerException $exception) {
            $this->logInfo(sprintf('revoke request failed with %s: %s', $exception->getErrorType(), $exception->getHint() ?? $exception->getMessage()), $parameters['client_id'] ?? null);
            return $this->tokenEndpointResponse($exception->generateHttpResponse(new Response()));
        }
        return $this->tokenEndpointResponse(new Response(200, ['Content-Type' => 'text/plain; charset=utf-8']));
    }

    /**
     * The form parameters of a token or revoke request. Every value must be a string (`code[]=…` is malformed, and
     * league would fail on it with a type error instead of an OAuth error).
     *
     * @return array<string, string>
     * @throws OAuthServerException
     */
    private function formParameters(): array
    {
        $body = $this->request->getHttpRequest()->getParsedBody();
        if ($body === null) {
            return [];
        }
        if (!is_array($body)) {
            throw OAuthServerException::invalidRequest('body', 'The request body must be application/x-www-form-urlencoded');
        }
        foreach ($body as $name => $value) {
            if (!is_string($value)) {
                throw OAuthServerException::invalidRequest((string)$name, sprintf('The `%s` parameter must be a string', $name));
            }
        }
        return $body;
    }

    /**
     * The code exchange gets the same client repository as the authorize request: league's own redirect URI check is
     * port-strict for localhost, so a code issued for http://localhost:54321/callback could not be exchanged without
     * it. league then still requires the redirect_uri to equal the one the code was issued for.
     *
     * @throws OAuthServerException
     */
    private function clientsForCodeExchange(string $clientId, string $redirectUri): ValidatedRedirectClientRepository
    {
        if ($clientId === '') {
            throw OAuthServerException::invalidRequest('client_id');
        }
        if ($redirectUri === '') {
            throw OAuthServerException::invalidRequest('redirect_uri');
        }
        try {
            return ValidatedRedirectClientRepository::forRequest($this->clientRepository, $this->redirectUriPolicy, $clientId, $redirectUri);
        } catch (UnknownClient) {
            if ($this->clientRepository->getClientEntity($clientId) === null) {
                throw OAuthServerException::invalidClient($this->request->getHttpRequest());
            }
            // no code can have been issued for a redirect URI the client never registered
            throw OAuthServerException::invalidGrant('Invalid redirect URI');
        }
    }

    /**
     * Copies league's response into the action response; never cached (RFC 6749 section 5.1).
     */
    private function tokenEndpointResponse(ResponseInterface $response): string
    {
        $this->response->setStatusCode($response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            $lowerName = strtolower((string)$name);
            if ($lowerName === 'content-type') {
                $this->response->setContentType($response->getHeaderLine((string)$name));
            } elseif ($lowerName !== 'cache-control' && $lowerName !== 'pragma') {
                $this->response->setHttpHeader((string)$name, $values);
            }
        }
        $this->response->setHttpHeader('Cache-Control', 'no-store');
        $this->response->setHttpHeader('Pragma', 'no-cache');
        return (string)$response->getBody();
    }

    /**
     * The authorize endpoint's pages and redirects carry codes or consent: never cached, never framed (clickjacking).
     */
    private function noStoreNoFrame(): void
    {
        $this->response->setHttpHeader('Cache-Control', 'no-store');
        $this->response->setHttpHeader('X-Frame-Options', 'DENY');
        $this->response->setHttpHeader('Content-Security-Policy', "frame-ancestors 'none'");
    }

    /**
     * Failed OAuth requests leave a trace (info): what went wrong and the host of the client_id. Never a code, token,
     * verifier or the full request.
     */
    private function logInfo(string $message, ?string $clientId = null): void
    {
        $host = is_string($clientId) ? parse_url($clientId, PHP_URL_HOST) : null;
        $host = is_string($host) ? substr((string)preg_replace('/[^A-Za-z0-9.\-\[\]:]/', '', $host), 0, 255) : null;
        $this->logger->info(
            'Editor access: ' . $message . ($host !== null && $host !== '' ? ' (client_id host ' . $host . ')' : ''),
            LogEnvironment::fromMethodName(__METHOD__)
        );
    }

    private function backendAccount(): ?Account
    {
        return $this->securityContext->getAccountByAuthenticationProviderName(self::BACKEND_PROVIDER);
    }

    /**
     * The privilege target, evaluated for the roles of the Neos backend account only (with their parent roles).
     */
    private function hasEditorAccess(Account $account): bool
    {
        return $this->editorAccessPermission->isGrantedTo($account);
    }

    private function session(): SessionInterface
    {
        $session = $this->sessionManager->getCurrentSession();
        if (!$session->isStarted()) {
            $session->start();
        }
        return $session;
    }

    /**
     * The Neos backend interface language of the user, like the Neos backend modules.
     */
    private function useInterfaceLanguageOf(?Account $account): void
    {
        $language = null;
        $user = $account !== null ? $this->neosUser($account) : null;
        if ($user !== null) {
            $language = $user->getPreferences()->getInterfaceLanguage();
        }
        // same fallback as the MCP instructions (Instructions::locale())
        $language = is_string($language) && $language !== '' ? $language : ($this->defaultInterfaceLanguage ?: 'nl');
        try {
            $locale = new Locale($language);
        } catch (\Neos\Flow\I18n\Exception\InvalidLocaleIdentifierException) {
            $locale = new Locale('nl');
        }
        $this->i18nService->getConfiguration()->setCurrentLocale($locale);
        $this->view->assign('language', $locale->getLanguage());
    }

    private function neosUser(Account $account): ?User
    {
        $party = $this->partyService->getAssignedPartyOfAccount($account);
        return $party instanceof User ? $party : null;
    }

    private function userName(Account $account): string
    {
        $name = $this->neosUser($account)?->getName()->getFullName();
        return is_string($name) && trim($name) !== '' ? trim($name) : $account->getAccountIdentifier();
    }

    /**
     * Neos 8 has no per-site permissions: all sites of the instance, as neos_list_sites lists them.
     *
     * @return list<string>
     */
    private function siteNames(): array
    {
        $names = [];
        /** @var Site $site */
        foreach ($this->siteRepository->findAll() as $site) {
            $names[] = (string)$site->getName();
        }
        return $names;
    }

    /**
     * The error page (400). The cause goes to the log only: the page itself never says why.
     */
    private function renderError(string $cause, ?string $clientId = null): string
    {
        $this->logInfo('authorize/consent error page: ' . $cause, $clientId);
        $this->response->setStatusCode(400);
        $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'Error.html');
        return $this->renderHtml();
    }

    /**
     * @param string $redirectUri a redirect URI verified by ValidatedRedirectClientRepository
     */
    private function renderNoAccess(string $redirectUri, ?string $state, ?string $clientId = null): string
    {
        $accountIdentifier = $this->backendAccount()?->getAccountIdentifier();
        $this->logInfo(sprintf(
            'no-access page shown to account "%s": no role with Editor access',
            is_string($accountIdentifier) ? substr((string)preg_replace('/[^\x20-\x7E]/', '', $accountIdentifier), 0, 255) : 'unknown'
        ), $clientId);
        $this->response->setStatusCode(403);
        $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'NoAccess.html');
        $this->view->assign('backUri', $this->appendQuery($redirectUri, [
            'error' => 'access_denied',
            'state' => $state,
            'iss' => $this->editorAccessConfiguration->issuer(),
        ]));
        return $this->renderHtml();
    }

    /**
     * Renders the prepared template as an HTML page. The content type is set explicitly: without it the page is
     * labelled by Flow's content negotiation (application/json when the Accept header is a wildcard or missing).
     */
    private function renderHtml(): string
    {
        $this->response->setContentType(self::HTML_CONTENT_TYPE);
        // Flow 8 renders a string, Flow 9 a stream
        return (string)$this->view->render();
    }

    /**
     * @param string $redirectUri a redirect URI verified by ValidatedRedirectClientRepository
     * @param array<string, string|null> $parameters
     * @return never
     */
    private function redirectToClient(string $redirectUri, array $parameters): void
    {
        $parameters['iss'] = $this->editorAccessConfiguration->issuer();
        $this->redirectToUri($this->appendQuery($redirectUri, $parameters), 0, 302);
    }

    /**
     * @param array<string, string|null> $parameters null values are left out
     */
    private function appendQuery(string $uri, array $parameters): string
    {
        $query = http_build_query(array_filter($parameters, static fn ($value) => $value !== null), '', '&', PHP_QUERY_RFC3986);
        if ($query === '') {
            return $uri;
        }
        return $uri . (str_contains($uri, '?') ? '&' : '?') . $query;
    }
}
