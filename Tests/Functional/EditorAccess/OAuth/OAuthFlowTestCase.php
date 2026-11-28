<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use GuzzleHttp\Psr7\Response;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\Flow\Cache\CacheManager;
use Neos\Flow\Session\Aspect\LazyLoadingAspect;
use Neos\Flow\Session\SessionManagerInterface;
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
 * Shared setup of the OAuth flow tests over HTTP: real Neos users and logins (session cookie jar), a stubbed CIMD
 * fetch, and the Testing-context adjustments that make Flow behave like Neos (see setUp).
 */
abstract class OAuthFlowTestCase extends FunctionalTestCase
{
    protected static $testablePersistenceEnabled = true;

    protected $testableHttpEnabled = true;

    protected const BASE = 'http://localhost';
    protected const CLIENT_ID = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
    protected const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    protected const ISSUER = 'https://neos.test';
    protected const PASSWORD = 'secret-password';
    protected const NO_ACCESS_NL = 'Je hebt geen toegang tot de AI-assistent. Vraag je beheerder om toegang.';
    // a valid S256 challenge (43 chars, RFC 7636 alphabet)
    protected const CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    /** @var array<string, string> */
    private array $cookies = [];

    protected string $clientName = 'Claude';

    protected ?array $originalSettings = null;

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
        // Flow 9: singletons (the session-scope aspect, the authentication manager, the security context) keep the
        // SessionManager they got first, while the session middleware of every request gets the object manager's
        // current one. After earlier tests these can differ, and a session started on login or on an intercepted
        // request is then never sent as a cookie. Use the aspect's one (readonly there) everywhere, as in production.
        $sessionManager = ObjectAccess::getProperty($this->objectManager->get(LazyLoadingAspect::class), 'sessionManager', true);
        $this->objectManager->setInstance(SessionManagerInterface::class, $sessionManager);
        foreach ([AuthenticationProviderManager::class, SecurityContext::class] as $className) {
            $object = $this->objectManager->get($className);
            ObjectAccess::setProperty($object, 'sessionManager', $sessionManager, true);
        }

        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        $this->originalSettings = ObjectAccess::getProperty($configuration, 'settings', true);

        $resolver = $this->objectManager->get(ClientMetadataResolver::class);
        $this->originalCache = ObjectAccess::getProperty($resolver, 'cache', true);
        $this->objectManager->get(CacheManager::class)->getCache('UpAssist_Neos_Mcp_ClientMetadata')->flush();
        $test = $this;
        $resolver->setHttpClient(new class($test) implements ClientInterface {
            public function __construct(private OAuthFlowTestCase $test)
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
    protected function resetTokens(): void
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

    protected function createFixture(): void
    {
        // Neos 9: no live workspace needed here (the OAuth flow does not touch the content repository)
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

    protected function createUser(string $username, string $firstName, string $lastName, array $roles, string $language): void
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
     * @param bool $withCookies false: like Claude's token requests, without the browser's session cookie
     * @param array<string, string> $headers extra request headers, e.g. Accept
     */
    protected function send(string $method, string $uri, array $body = [], bool $withCookies = true, array $headers = []): ResponseInterface
    {
        if (!str_contains($uri, '://')) {
            $uri = self::BASE . '/' . ltrim($uri, '/');
        }
        $request = $this->objectManager->get(ServerRequestFactoryInterface::class)->createServerRequest($method, $uri);
        $query = [];
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $request = $request->withQueryParams($query)->withCookieParams($withCookies ? $this->cookies : []);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($body !== []) {
            $request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/x-www-form-urlencoded');
        }
        $response = $this->browser->sendRequest($request);
        if (!$withCookies) {
            return $response;
        }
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
    protected function authorizeUri(array $override = []): string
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

    protected function login(string $username): void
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
    protected function consentForm(string $html): array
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
    protected function parsedBody(array $fields): array
    {
        unset($fields['__action']);
        $body = [];
        parse_str(http_build_query($fields), $body);
        return $body;
    }

    /**
     * @return array<string, string>
     */
    protected function redirectQuery(ResponseInterface $response, string $expectedTarget): array
    {
        self::assertContains($response->getStatusCode(), [302, 303], 'expected a redirect, got ' . $response->getStatusCode() . ': ' . substr((string)$response->getBody(), 0, 800));
        $location = $response->getHeaderLine('Location');
        self::assertStringStartsWith($expectedTarget . '?', $location);
        $query = [];
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        return $query;
    }

    protected function assertNoCodeAnywhere(ResponseInterface $response): void
    {
        self::assertStringNotContainsString('code=', $response->getHeaderLine('Location'));
        self::assertStringNotContainsString('code=', (string)$response->getBody());
    }

    protected function openConsent(string $username = 'editor', array $override = []): array
    {
        $this->login($username);
        $response = $this->send('GET', $this->authorizeUri($override));
        self::assertSame(200, $response->getStatusCode(), substr((string)$response->getBody(), 0, 2000));
        return [$response, $this->consentForm((string)$response->getBody())];
    }

    protected function useSettings(array $editorAccess): void
    {
        $configuration = $this->objectManager->get(EditorAccessConfiguration::class);
        ObjectAccess::setProperty($configuration, 'settings', $editorAccess, true);
    }
}
