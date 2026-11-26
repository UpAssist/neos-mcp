<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use GuzzleHttp\Psr7\Response;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Flow\Cache\CacheManager;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Authentication\AuthenticationProviderManager;
use Neos\Flow\Security\Authentication\TokenAndProviderFactoryInterface;
use Neos\Flow\Security\Authentication\TokenInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Cryptography\HashService;
use Neos\Flow\Tests\FunctionalTestCase;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\UserService;
use Neos\Utility\ObjectAccess;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataResolver;

/**
 * The authorize flow over HTTP: metadata, Neos backend login and return to the authorize URL, the no-access page,
 * consent (CSRF, single-use pending authorization) and the redirects back to the client.
 */
class AuthorizeFlowTest extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    protected $testableHttpEnabled = true;

    private const BASE = 'http://localhost';
    private const CLIENT_ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const ISSUER = 'https://neos.test';
    private const PASSWORD = 'secret-password';
    private const NO_ACCESS_NL = 'Je hebt geen toegang tot de AI-assistent. Vraag je beheerder om toegang.';
    // a valid S256 challenge (43 chars, RFC 7636 alphabet)
    private const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    /** @var array<string, string> */
    private array $cookies = [];

    private string $clientName = 'Claude';

    private ?array $originalSettings = null;

    private ?FrontendInterface $originalCache = null;

    /** @var list<array{object, mixed}> */
    private array $originalEntryPoints = [];

    /** @var array<class-string, int> */
    private array $originalStrategies = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->browser->setFollowRedirects(false);
        $this->cookies = [];

        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        $this->originalSettings = ObjectAccess::getProperty($configuration, 'settings', true);

        $resolver = $this->objectManager->get(ClientMetadataResolver::class);
        $this->originalCache = ObjectAccess::getProperty($resolver, 'cache', true);
        $this->objectManager->get(CacheManager::class)->getCache('UpAssist_Neos_Mcp_ClientMetadata')->flush();
        $test = $this;
        $resolver->setHttpClient(new class($test) implements ClientInterface {
            public function __construct(private AuthorizeFlowTest $test)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->test->metadataResponse((string)$request->getUri());
            }
        });

        // Testing context: the TestingProvider has no request pattern and an entry point of its own, which would
        // win over the Neos login. Production has no such provider.
        $this->resetTokens();
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            if ($token->getAuthenticationProviderName() === 'TestingProvider') {
                $this->originalEntryPoints[] = [$token, ObjectAccess::getProperty($token, 'entryPoint', true)];
                ObjectAccess::setProperty($token, 'entryPoint', null, true);
            }
        }

        // Testing context uses "anyToken", which never asks for a login; Neos runs with "oneToken".
        foreach ([AuthenticationProviderManager::class, SecurityContext::class] as $className) {
            $object = $this->objectManager->get($className);
            $this->originalStrategies[$className] = ObjectAccess::getProperty($object, 'authenticationStrategy', true);
            ObjectAccess::setProperty($object, 'authenticationStrategy', SecurityContext::AUTHENTICATE_ONE_TOKEN, true);
        }

        $this->createFixture();
    }

    /**
     * The token objects live in a singleton for the whole test run; a login of an earlier test must not leak.
     */
    private function resetTokens(): void
    {
        foreach ($this->objectManager->get(TokenAndProviderFactoryInterface::class)->getTokens() as $token) {
            $token->setAuthenticationStatus(TokenInterface::NO_CREDENTIALS_GIVEN);
        }
    }

    public function tearDown(): void
    {
        $this->resetTokens();
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        ObjectAccess::setProperty($configuration, 'settings', $this->originalSettings, true);
        $resolver = $this->objectManager->get(ClientMetadataResolver::class);
        ObjectAccess::setProperty($resolver, 'httpClient', null, true);
        ObjectAccess::setProperty($resolver, 'cache', $this->originalCache, true);
        $this->objectManager->get(CacheManager::class)->getCache('UpAssist_Neos_Mcp_ClientMetadata')->flush();
        foreach ($this->originalStrategies as $className => $strategy) {
            $object = $this->objectManager->get($className);
            ObjectAccess::setProperty($object, 'authenticationStrategy', $strategy, true);
        }
        foreach ($this->originalEntryPoints as [$token, $entryPoint]) {
            ObjectAccess::setProperty($token, 'entryPoint', $entryPoint, true);
        }
        parent::tearDown();
    }

    /**
     * Called by the stubbed HTTP client of the CIMD resolver.
     */
    public function metadataResponse(string $url): ResponseInterface
    {
        if ($url !== self::CLIENT_ID) {
            return new Response(404);
        }
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'client_id' => self::CLIENT_ID,
            'client_name' => $this->clientName,
            'redirect_uris' => [self::REDIRECT, 'http://localhost/callback', 'http://127.0.0.1/callback'],
        ], JSON_THROW_ON_ERROR));
    }

    private function createFixture(): void
    {
        $workspaceRepository = $this->objectManager->get(WorkspaceRepository::class);
        if ($workspaceRepository->findByIdentifier('live') === null) {
            $workspaceRepository->add(new Workspace('live'));
        }
        foreach (['test-site' => 'Test Site', 'second-site' => 'Zulu Site'] as $nodeName => $name) {
            $site = new Site($nodeName);
            $site->setName($name);
            $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
            $this->objectManager->get(SiteRepository::class)->add($site);
        }
        $this->persistenceManager->persistAll();

        $this->createUser('editor', 'Eva', 'Editor', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess'], 'nl');
        $this->createUser('plain', 'Piet', 'Plain', ['Neos.Neos:Editor'], 'nl');
        $this->createUser('english', 'Emma', 'English', ['Neos.Neos:Editor'], 'en');
    }

    private function createUser(string $username, string $firstName, string $lastName, array $roles, string $language): void
    {
        $userService = $this->objectManager->get(UserService::class);
        $user = $userService->createUser($username, self::PASSWORD, $firstName, $lastName, $roles, 'Neos.Neos:Backend');
        $user->getPreferences()->setInterfaceLanguage($language);
        $userService->updateUser($user);
        // bcrypt is slow; pbkdf2 keeps the logins in this test fast
        /** @var Account $account */
        $account = $user->getAccounts()->first();
        $account->setCredentialsSource($this->objectManager->get(HashService::class)->hashPassword(self::PASSWORD, 'pbkdf2'));
        $this->objectManager->get(AccountRepository::class)->update($account);
        $this->persistenceManager->persistAll();
    }

    // ---- HTTP helpers ----------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $uri, array $body = []): ResponseInterface
    {
        if (!str_contains($uri, '://')) {
            $uri = self::BASE . '/' . ltrim($uri, '/');
        }
        $request = $this->objectManager->get(ServerRequestFactoryInterface::class)->createServerRequest($method, $uri);
        $query = [];
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $request = $request->withQueryParams($query)->withCookieParams($this->cookies);
        if ($body !== []) {
            $request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        }
        $response = $this->browser->sendRequest($request);
        foreach ($response->getHeader('Set-Cookie') as $line) {
            [$pair] = explode(';', $line, 2);
            [$name, $value] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
            $this->cookies[urldecode($name)] = urldecode($value);
        }
        return $response;
    }

    /**
     * @param array<string, string|null> $override null removes a parameter
     */
    private function authorizeUri(array $override = []): string
    {
        $params = array_merge([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'scope' => 'neos:read neos:write neos:publish',
            'state' => 'state-123',
            'code_challenge' => self::CHALLENGE,
            'code_challenge_method' => 'S256',
        ], $override);
        return 'neos/mcp/oauth/authorize?' . http_build_query(array_filter($params, fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986);
    }

    private function login(string $username): void
    {
        $response = $this->send('POST', 'neos/login', [
            '__authentication' => ['Neos' => ['Flow' => ['Security' => ['Authentication' => ['Token' => ['UsernamePassword' => [
                'username' => $username,
                'password' => self::PASSWORD,
            ]]]]]]],
        ]);
        self::assertSame(303, $response->getStatusCode(), 'login failed: ' . substr((string)$response->getBody(), 0, 500));
    }

    /**
     * @return array<string, string> all hidden inputs and the action of the consent form
     */
    private function consentForm(string $html): array
    {
        self::assertSame(1, preg_match('#<form[^>]*action="([^"]*)"[^>]*>(.*?)</form>#s', $html, $form), 'no consent form');
        preg_match_all('#<input[^>]*type="hidden"[^>]*>#', $form[2], $inputs);
        $fields = ['__action' => html_entity_decode($form[1])];
        foreach ($inputs[0] as $input) {
            preg_match('#name="([^"]*)"#', $input, $name);
            preg_match('#value="([^"]*)"#', $input, $value);
            $fields[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
        }
        return $fields;
    }

    /**
     * Turns flat form field names (a[b][c]) into the nested array a parsed body has.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function parsedBody(array $fields): array
    {
        unset($fields['__action']);
        $body = [];
        parse_str(http_build_query($fields), $body);
        return $body;
    }

    /**
     * @return array<string, string>
     */
    private function redirectQuery(ResponseInterface $response, string $expectedTarget): array
    {
        self::assertContains($response->getStatusCode(), [302, 303], 'expected a redirect, got ' . $response->getStatusCode() . ': ' . substr((string)$response->getBody(), 0, 800));
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith($expectedTarget . '?', $location);
        $query = [];
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        return $query;
    }

    private function assertNoCodeAnywhere(ResponseInterface $response): void
    {
        self::assertStringNotContainsString('code=', $response->getHeaderLine('Location'));
        self::assertStringNotContainsString('code=', (string)$response->getBody());
    }

    private function openConsent(string $username = 'editor', array $override = []): array
    {
        $this->login($username);
        $response = $this->send('GET', $this->authorizeUri($override));
        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 2000));
        return [$response, $this->consentForm((string)$response->getBody())];
    }

    private function useSettings(array $editorAccess): void
    {
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        ObjectAccess::setProperty($configuration, 'settings', $editorAccess, true);
    }

    // ---- tests -------------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testMetadataDocument(): void
    {
        $response = $this->send('GET', '.well-known/oauth-authorization-server');

        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 1500));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER . '/neos/mcp/oauth/authorize',
            'token_endpoint' => self::ISSUER . '/neos/mcp/oauth/token',
            'revocation_endpoint' => self::ISSUER . '/neos/mcp/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'scopes_supported' => ['neos:read', 'neos:write', 'neos:publish'],
            'authorization_response_iss_parameter_supported' => true,
        ], json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @test
     */
    public function testUnauthenticatedRedirectsToNeosLogin(): void
    {
        $authorizeUri = $this->authorizeUri(['redirect_uri' => 'http://localhost:54321/callback']);
        $response = $this->send('GET', $authorizeUri);

        self::assertSame(303, $response->getStatusCode(), substr((string)$response->getBody(), 0, 1500));
        self::assertSame(self::BASE . '/neos/login', $response->getHeaderLine('Location'));
        $this->assertNoCodeAnywhere($response);

        // after the login Flow sends the user back to the intercepted authorize request, with all its parameters
        $login = $this->send('POST', 'neos/login', [
            '__authentication' => ['Neos' => ['Flow' => ['Security' => ['Authentication' => ['Token' => ['UsernamePassword' => [
                'username' => 'editor',
                'password' => self::PASSWORD,
            ]]]]]]],
        ]);
        self::assertSame(303, $login->getStatusCode());
        $location = $login->getHeaderLine('Location');
        self::assertSame(self::BASE . '/neos/mcp/oauth/authorize', strtok($location, '?'));
        $expected = [];
        $actual = [];
        parse_str((string)parse_url($authorizeUri, PHP_URL_QUERY), $expected);
        parse_str((string)parse_url($location, PHP_URL_QUERY), $actual);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);

        $consent = $this->send('GET', $location);
        self::assertSame(200, $consent->getStatusCode());
        self::assertStringContainsString('Toestaan', (string)$consent->getBody());
    }

    /**
     * Review Focus 1.
     *
     * @test
     */
    public function testUserWithoutRoleSeesNoAccessPage(): void
    {
        $this->login('plain');
        $response = $this->send('GET', $this->authorizeUri());
        $body = (string)$response->getBody();

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString(self::NO_ACCESS_NL, $body);
        self::assertSame('', $response->getHeaderLine('Location'));
        $this->assertNoCodeAnywhere($response);
        self::assertStringNotContainsString('Toestaan', $body);

        // "Terug naar Claude" leads to the (validated) redirect_uri with access_denied, state and iss
        self::assertSame(1, preg_match('#<a[^>]*href="([^"]*)"[^>]*>\s*Terug naar Claude\s*</a>#', $body, $link), $body);
        $href = html_entity_decode($link[1]);
        self::assertStringStartsWith(self::REDIRECT . '?', $href);
        $query = [];
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        self::assertSame(['error' => 'access_denied', 'state' => 'state-123', 'iss' => self::ISSUER], $query);
    }

    /**
     * @test
     */
    public function testNoAccessPageIsTranslatedForEnglishUsers(): void
    {
        $this->login('english');
        $response = $this->send('GET', $this->authorizeUri());

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('You do not have access to the AI assistant. Ask your administrator for access.', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function testConsentAllowRedirectsWithCodeAndIss(): void
    {
        [$page, $form] = $this->openConsent();
        $html = (string)$page->getBody();
        self::assertStringContainsString(
            'Claude wil namens jou (Eva Editor) werken op Test Site, Zulu Site: content lezen, wijzigen in je eigen AI-workspace en publiceren als je daarom vraagt.',
            $html
        );
        self::assertStringContainsString('Toestaan', $html);
        self::assertStringContainsString('Weigeren', $html);
        self::assertNotEmpty($form['__csrfToken'] ?? '', 'consent form has no CSRF token');
        self::assertStringContainsString('Neos.Neos/Styles/Login.css', $html, 'Neos backend styles');

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);

        $query = $this->redirectQuery($response, self::REDIRECT);
        self::assertSame(['code', 'state', 'iss'], array_keys($query));
        self::assertNotSame('', $query['code']);
        self::assertSame('state-123', $query['state']);
        self::assertSame(self::ISSUER, $query['iss']);

        // the pending authorization is single-use
        $replay = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);
        self::assertSame(400, $replay->getStatusCode());
        $this->assertNoCodeAnywhere($replay);
    }

    /**
     * @test
     */
    public function testConsentDenyRedirectsWithAccessDenied(): void
    {
        [, $form] = $this->openConsent();

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'deny']);

        $query = $this->redirectQuery($response, self::REDIRECT);
        self::assertSame(['error' => 'access_denied', 'state' => 'state-123', 'iss' => self::ISSUER], $query);
    }

    /**
     * Claude Code registers portless loopback URIs and requests one with a port (RFC 8252 section 7.3).
     *
     * @test
     */
    public function testLoopbackRedirectWithPortMatchesPortlessRegistration(): void
    {
        [, $form] = $this->openConsent('editor', ['redirect_uri' => 'http://localhost:54321/callback']);

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);

        $query = $this->redirectQuery($response, 'http://localhost:54321/callback');
        self::assertArrayHasKey('code', $query);
        self::assertSame(self::ISSUER, $query['iss']);
    }

    /**
     * @test
     */
    public function testRejectsMissingPkce(): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri(['code_challenge' => null, 'code_challenge_method' => null]));

        $query = $this->redirectQuery($response, self::REDIRECT);
        self::assertSame('invalid_request', $query['error']);
        self::assertSame('state-123', $query['state']);
        self::assertSame(self::ISSUER, $query['iss']);
        $this->assertNoCodeAnywhere($response);
    }

    /**
     * @test
     */
    public function testRejectsPlainPkce(): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri(['code_challenge_method' => 'plain']));

        $query = $this->redirectQuery($response, self::REDIRECT);
        self::assertSame('invalid_request', $query['error']);
        $this->assertNoCodeAnywhere($response);
    }

    /**
     * @return array<string, array{array<string, string|null>}>
     */
    public static function invalidClientRequests(): array
    {
        return [
            'redirect not registered' => [['redirect_uri' => 'https://evil.example/callback']],
            'lookalike redirect' => [['redirect_uri' => 'https://claude.ai.evil.com/api/mcp/auth_callback']],
            'loopback without port' => [['redirect_uri' => 'http://localhost/callback']],
            'loopback other host' => [['redirect_uri' => 'http://localhost.evil.com:80/callback']],
            'missing redirect' => [['redirect_uri' => null]],
            'unknown client' => [['client_id' => 'https://evil.example/client.json']],
            'missing client' => [['client_id' => null]],
        ];
    }

    /**
     * RFC 6749 section 4.1.2.1: never redirect to an unverified redirect_uri.
     *
     * @test
     * @dataProvider invalidClientRequests
     */
    public function testInvalidClientOrRedirectUriRendersErrorWithoutRedirect(array $override): void
    {
        $this->login('plain');
        $response = $this->send('GET', $this->authorizeUri($override));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        $this->assertNoCodeAnywhere($response);
        self::assertStringNotContainsString('evil', (string)$response->getBody());
        self::assertStringNotContainsString('Terug naar Claude', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function testConsentWithoutCsrfTokenIsRejected(): void
    {
        [, $form] = $this->openConsent();
        unset($form['__csrfToken']);

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);

        self::assertSame(403, $response->getStatusCode());
        $this->assertNoCodeAnywhere($response);
    }

    /**
     * @test
     */
    public function testConsentWithoutMatchingPendingAuthorizationFails(): void
    {
        [, $form] = $this->openConsent();
        $form['pendingAuthorization'] = 'not-the-pending-one';

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);

        self::assertSame(400, $response->getStatusCode());
        $this->assertNoCodeAnywhere($response);
    }

    /**
     * @test
     */
    public function testClientNameAndSiteNamesAreEscaped(): void
    {
        $this->clientName = '<script>alert(1)</script>';
        $site = $this->objectManager->get(SiteRepository::class)->findOneByNodeName('second-site');
        $site->setName('<b>Bold</b>');
        $this->objectManager->get(SiteRepository::class)->update($site);
        $this->persistenceManager->persistAll();

        [$page] = $this->openConsent();
        $html = (string)$page->getBody();

        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringNotContainsString('<b>Bold</b>', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt;', $html);
    }

    /**
     * @test
     */
    public function testDisabledReturns404(): void
    {
        $this->login('editor');
        $this->useSettings(['enabled' => false] + $this->originalSettings);

        self::assertSame(404, $this->send('GET', '.well-known/oauth-authorization-server')->getStatusCode());
        self::assertSame(404, $this->send('GET', $this->authorizeUri())->getStatusCode());
        self::assertSame(404, $this->send('POST', 'neos/mcp/oauth/authorize', ['decision' => 'allow'])->getStatusCode());
    }

    /**
     * @test
     */
    public function testDisabledReturns404AlsoWhenNotLoggedIn(): void
    {
        $this->useSettings(['enabled' => false] + $this->originalSettings);

        $response = $this->send('GET', $this->authorizeUri());

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
    }

    /**
     * @test
     */
    public function testMisconfiguredReturns503WithMissingKeys(): void
    {
        $settings = $this->originalSettings;
        $settings['resourceUrl'] = '';
        $settings['oauth']['privateKey'] = '';
        $this->useSettings($settings);
        $expected = ['error' => 'editor_access_misconfigured', 'missing' => ['resourceUrl', 'oauth.privateKey']];

        foreach ([['GET', '.well-known/oauth-authorization-server'], ['GET', $this->authorizeUri()], ['POST', 'neos/mcp/oauth/authorize']] as [$method, $uri]) {
            $response = $this->send($method, $uri, $method === 'POST' ? ['decision' => 'allow'] : []);
            self::assertSame(503, $response->getStatusCode(), $method . ' ' . $uri . substr((string)$response->getBody(), 0, 1500));
            self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame($expected, json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
        }
    }
}
