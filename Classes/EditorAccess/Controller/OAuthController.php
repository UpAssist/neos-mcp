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
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Policy\PolicyService;
use Neos\Flow\Security\Policy\Role;
use Neos\Flow\Session\SessionInterface;
use Neos\Flow\Session\SessionManagerInterface;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\AuthorizationServerFactory;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\UserEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\RedirectUriPolicy;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ClientRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\ValidatedRedirectClientRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\UnknownClient;

/**
 * Authorization server endpoints of Editor access: metadata (RFC 8414), authorize and consent.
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
 */
class OAuthController extends ActionController
{
    public const PENDING_AUTHORIZATION_SESSION_KEY = 'UpAssist.Neos.Mcp.pendingAuthorization';
    public const EDITOR_ACCESS_PRIVILEGE_TARGET = 'UpAssist.Neos.Mcp:EditorAccess';
    public const BACKEND_PROVIDER = 'Neos.Neos:Backend';
    public const SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    /**
     * Same lifetime as the authorization code.
     */
    private const PENDING_LIFETIME_SECONDS = 600;

    private const TEMPLATE_PATH = 'resource://UpAssist.Neos.Mcp/Private/Templates/EditorAccess/OAuth/';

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
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var PolicyService
     */
    protected $policyService;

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
            $this->editorAccessConfiguration->assertComplete();
        } catch (EditorAccessMisconfigured $exception) {
            $this->response->setContentType('application/json');
            $this->throwStatus(503, null, json_encode([
                'error' => 'editor_access_misconfigured',
                'missing' => $exception->getMissingKeys(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * GET /.well-known/oauth-authorization-server
     */
    public function metadataAction(): string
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
        $account = $this->backendAccount();
        $this->useInterfaceLanguageOf($account);

        $query = $this->request->getHttpRequest()->getQueryParams();
        $clientId = $query['client_id'] ?? null;
        $redirectUri = $query['redirect_uri'] ?? null;
        $state = isset($query['state']) && is_string($query['state']) ? $query['state'] : null;
        if (!is_string($clientId) || $clientId === '' || !is_string($redirectUri) || $redirectUri === '') {
            return $this->renderError();
        }
        try {
            $clients = ValidatedRedirectClientRepository::forRequest($this->clientRepository, $this->redirectUriPolicy, $clientId, $redirectUri);
        } catch (UnknownClient) {
            return $this->renderError();
        }

        // From here on the redirect_uri is verified: errors go back to the client.
        try {
            $authorizationRequest = $this->authorizationServerFactory->create($clients)
                ->validateAuthorizationRequest($this->request->getHttpRequest());
        } catch (OAuthServerException $exception) {
            if ($exception->getErrorType() === 'invalid_client') {
                return $this->renderError();
            }
            $error = $exception->getErrorType() === 'unsupported_grant_type' ? 'unsupported_response_type' : $exception->getErrorType();
            $this->redirectToClient($clients->redirectUri(), [
                'error' => $error,
                'error_description' => $exception->getMessage(),
                'state' => $state,
            ]);
        }

        if ($account === null || !$this->hasEditorAccess($account)) {
            return $this->renderNoAccess($clients->redirectUri(), $authorizationRequest->getState());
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
        return $this->view->render();
    }

    /**
     * POST /neos/mcp/oauth/authorize (Flow's CSRF token is required, see the policy)
     */
    public function consentAction(string $pendingAuthorization = '', string $decision = ''): string
    {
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
            return $this->renderError();
        }

        /** @var AuthorizationRequest $authorizationRequest */
        $authorizationRequest = $pending['authorizationRequest'];
        $redirectUri = $authorizationRequest->getRedirectUri();
        if (!is_string($redirectUri)) {
            return $this->renderError();
        }
        try {
            // verified again: the client's metadata may have changed since the GET
            $clients = ValidatedRedirectClientRepository::forRequest(
                $this->clientRepository,
                $this->redirectUriPolicy,
                $authorizationRequest->getClient()->getIdentifier(),
                $redirectUri
            );
        } catch (UnknownClient) {
            return $this->renderError();
        }

        if (!$this->hasEditorAccess($account)) {
            return $this->renderNoAccess($clients->redirectUri(), $authorizationRequest->getState());
        }

        if ($decision === 'deny') {
            $this->redirectToClient($clients->redirectUri(), ['error' => 'access_denied', 'state' => $authorizationRequest->getState()]);
        }
        if ($decision !== 'allow') {
            return $this->renderError();
        }

        $authorizationRequest->setClient($clients->client());
        $authorizationRequest->setUser(new UserEntity($account->getAccountIdentifier()));
        $authorizationRequest->setAuthorizationApproved(true);
        $response = $this->authorizationServerFactory->create($clients)
            ->completeAuthorizationRequest($authorizationRequest, new Response());
        $location = $response->getHeaderLine('Location');
        if (!str_starts_with($location, $clients->redirectUri() . '?')) {
            return $this->renderError();
        }
        $this->redirectToUri($this->appendQuery($location, ['iss' => $this->editorAccessConfiguration->issuer()]), 0, 302);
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
        $roles = [];
        foreach (['Neos.Flow:Everybody', 'Neos.Flow:AuthenticatedUser'] as $systemRole) {
            $roles[$systemRole] = $this->policyService->getRole($systemRole);
        }
        foreach ($account->getRoles() as $role) {
            $roles[$role->getIdentifier()] = $role;
            foreach ($role->getAllParentRoles() as $parentRole) {
                $roles[$parentRole->getIdentifier()] = $parentRole;
            }
        }
        return $this->privilegeManager->isPrivilegeTargetGrantedForRoles(array_values($roles), self::EDITOR_ACCESS_PRIVILEGE_TARGET);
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
        $language = is_string($language) && $language !== '' ? $language : ($this->defaultInterfaceLanguage ?: 'en');
        try {
            $locale = new Locale($language);
        } catch (\Neos\Flow\I18n\Exception\InvalidLocaleIdentifierException) {
            $locale = new Locale('en');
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

    private function renderError(): string
    {
        $this->response->setStatusCode(400);
        $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'Error.html');
        return $this->view->render();
    }

    /**
     * @param string $redirectUri a redirect URI verified by ValidatedRedirectClientRepository
     */
    private function renderNoAccess(string $redirectUri, ?string $state): string
    {
        $this->response->setStatusCode(403);
        $this->view->setTemplatePathAndFilename(self::TEMPLATE_PATH . 'NoAccess.html');
        $this->view->assign('backUri', $this->appendQuery($redirectUri, [
            'error' => 'access_denied',
            'state' => $state,
            'iss' => $this->editorAccessConfiguration->issuer(),
        ]));
        return $this->view->render();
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
