<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use Neos\Neos\Domain\Repository\SiteRepository;
use Psr\Http\Message\ResponseInterface;

/**
 * The authorize flow over HTTP: metadata, Neos backend login and return to the authorize URL, the no-access page,
 * consent (CSRF, single-use pending authorization) and the redirects back to the client.
 */
class AuthorizeFlowTest extends OAuthFlowTestCase
{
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

    /**
     * Pages and redirects of the authorize endpoint are never cached and never framed (clickjacking on the consent).
     */
    private function assertNoStoreNoFrame(ResponseInterface $response): void
    {
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), 'Cache-Control (' . $response->getStatusCode() . ')');
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'), 'X-Frame-Options (' . $response->getStatusCode() . ')');
        self::assertSame("frame-ancestors 'none'", $response->getHeaderLine('Content-Security-Policy'), 'CSP (' . $response->getStatusCode() . ')');
    }

    /**
     * @test
     */
    public function testConsentPageAndCodeRedirectAreNotCachedOrFramed(): void
    {
        [$page, $form] = $this->openConsent();
        $this->assertNoStoreNoFrame($page);

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'allow']);
        self::assertArrayHasKey('code', $this->redirectQuery($response, self::REDIRECT));
        $this->assertNoStoreNoFrame($response);
    }

    /**
     * @test
     */
    public function testDenyRedirectIsNotCachedOrFramed(): void
    {
        [, $form] = $this->openConsent();

        $response = $this->send('POST', $form['__action'], $this->parsedBody($form) + ['decision' => 'deny']);
        $this->redirectQuery($response, self::REDIRECT);
        $this->assertNoStoreNoFrame($response);
    }

    /**
     * @test
     */
    public function testNoAccessErrorAndErrorRedirectAreNotCachedOrFramed(): void
    {
        $this->login('plain');
        $noAccess = $this->send('GET', $this->authorizeUri());
        self::assertSame(403, $noAccess->getStatusCode());
        $this->assertNoStoreNoFrame($noAccess);

        $error = $this->send('GET', $this->authorizeUri(['redirect_uri' => 'https://evil.example/callback']));
        self::assertSame(400, $error->getStatusCode());
        $this->assertNoStoreNoFrame($error);

        $this->resetTokens();
        $this->login('editor');
        $errorRedirect = $this->send('GET', $this->authorizeUri(['code_challenge_method' => 'plain']));
        self::assertSame('invalid_request', $this->redirectQuery($errorRedirect, self::REDIRECT)['error']);
        $this->assertNoStoreNoFrame($errorRedirect);
    }

    /**
     * Ruling "authenticated without role → NoAccess": also when the request itself is invalid (here: no PKCE), as
     * long as client and redirect_uri are verified.
     *
     * @test
     */
    public function testUserWithoutRoleSeesNoAccessPageAlsoForAnInvalidRequest(): void
    {
        $this->login('plain');
        $response = $this->send('GET', $this->authorizeUri(['code_challenge' => null, 'code_challenge_method' => null]));

        self::assertSame(403, $response->getStatusCode(), $response->getHeaderLine('Location'));
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertStringContainsString(self::NO_ACCESS_NL, (string)$response->getBody());
        $this->assertNoCodeAnywhere($response);
    }
}
