<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Module;

use Neos\Flow\Security\Context as SecurityContext;
use Neos\Neos\Controller\Backend\MenuHelper;
use Neos\Utility\ObjectAccess;
use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataResolver;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ScopeEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\RefreshTokenRepository;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth\OAuthFlowTestCase;

/**
 * The backend module "AI-assistent": over HTTP with real Neos logins, like the OAuth flow tests.
 */
class AiAssistantModuleTest extends OAuthFlowTestCase
{
    private const MODULE = 'neos/management/aiassistant';
    private const OTHER_CLIENT = 'https://claude.ai/oauth/other-client';

    private AccessTokenRepository $accessTokens;
    private RefreshTokenRepository $refreshTokens;

    public function setUp(): void
    {
        parent::setUp();
        $this->accessTokens = $this->objectManager->get(AccessTokenRepository::class);
        $this->refreshTokens = $this->objectManager->get(RefreshTokenRepository::class);
    }

    protected function createFixture(): void
    {
        parent::createFixture();
        $this->createUser('other', 'Otto', 'Other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess'], 'nl');
        $this->createUser('editor-en', 'Ellen', 'English', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess'], 'en');
        $this->createUser('admin', 'Ada', 'Admin', ['Neos.Neos:Administrator'], 'nl');
    }

    private function seed(string $id, string $account, string $clientId = self::CLIENT_ID, string $expiry = '+1 hour'): void
    {
        $token = $this->accessTokens->getNewToken(new ClientEntity($clientId, 'x', [self::REDIRECT]), [new ScopeEntity('neos:read')], $account);
        $token->setIdentifier($id);
        $token->setExpiryDateTime(new \DateTimeImmutable($expiry));
        $this->accessTokens->persistNewAccessToken($token);
        $refresh = $this->refreshTokens->getNewRefreshToken();
        $refresh->setIdentifier('rt-' . $id);
        $refresh->setAccessToken($token);
        $refresh->setExpiryDateTime(new \DateTimeImmutable('+30 days'));
        $this->refreshTokens->persistNewRefreshToken($refresh);
    }

    /**
     * Reads the database without the entity privilege filter, which needs the (after a rejected request closed) session.
     */
    private function accessRevoked(string $id): bool
    {
        $revoked = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($id, &$revoked) {
            $revoked = $this->accessTokens->isAccessTokenRevoked($id);
        });
        return $revoked;
    }

    private function refreshRevoked(string $id): bool
    {
        $revoked = null;
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($id, &$revoked) {
            $revoked = $this->refreshTokens->isRefreshTokenRevoked($id);
        });
        return $revoked;
    }

    /**
     * Any module page: it renders the backend menu. MenuHelper keeps the module list of the first user it served for the
     * rest of the (test) process, so it is reset for every user.
     */
    private function menuPage(): string
    {
        $reset = null;
        $menuHelper = $this->objectManager->get(MenuHelper::class);
        ObjectAccess::setProperty($menuHelper, 'moduleListFirstLevelCache', $reset, true);
        // any backend module page renders the menu; Neos 9: user settings (the Workspaces module needs a content repository)
        return (string)$this->send('GET', 'neos/user/usersettings')->getBody();
    }

    private function page(string $action = 'index'): ResponseInterface
    {
        $uri = self::MODULE . ($action === 'index' ? '' : '?moduleArguments%5B%40action%5D=' . $action);
        return $this->send('GET', $uri);
    }

    /**
     * @return list<array{action: string, fields: array<string, string>}> every form on the page
     */
    private function forms(string $html): array
    {
        preg_match_all('#<form[^>]*action="([^"]*)"[^>]*>(.*?)</form>#s', $html, $forms, PREG_SET_ORDER);
        $result = [];
        foreach ($forms as $form) {
            preg_match_all('#<input[^>]*type="hidden"[^>]*>#', $form[2], $inputs);
            $fields = [];
            foreach ($inputs[0] as $input) {
                preg_match('#name="([^"]*)"#', $input, $name);
                preg_match('#value="([^"]*)"#', $input, $value);
                $fields[html_entity_decode($name[1])] = html_entity_decode($value[1] ?? '');
            }
            $result[] = ['action' => html_entity_decode($form[1]), 'fields' => $fields];
        }
        return $result;
    }

    private function postForm(array $form, array $extra = []): ResponseInterface
    {
        $body = [];
        parse_str(http_build_query($form['fields'] + $extra), $body);
        return $this->send('POST', $form['action'], $body);
    }

    /**
     * @test
     */
    public function testEditorSeesUrlAndOwnConnections(): void
    {
        $this->clientName = 'Claude <i>Desktop</i>';
        $this->objectManager->get(ClientMetadataResolver::class)->resolve(self::CLIENT_ID);
        $this->seed('at-own', 'editor');
        $this->seed('at-foreign', 'other', self::OTHER_CLIENT);
        $this->login('editor');

        $response = $this->page();
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        self::assertStringContainsString('https://neos.test/neos/mcp/server', $html);
        self::assertStringContainsString('Plugins', $html);
        self::assertStringContainsString('Customize', $html);
        self::assertStringContainsString('Add custom connector', $html);
        self::assertStringContainsString('claude mcp add --transport http', $html);
        self::assertStringContainsString('Owner', $html);
        self::assertStringContainsString('AI-assistent', $html);
        // where the editor reviews the AI changes (Neos 8: the Workspaces module, not switching workspaces)
        self::assertStringContainsString('Beheer → Werkruimten (Workspaces), bij &quot;AI – Eva Editor&quot; (open de beoordeling)', $html);
        self::assertStringContainsString('niet als je eigen doel-workspace', $html);
        // client name from the cached metadata document, escaped
        self::assertStringContainsString('Claude &lt;i&gt;Desktop&lt;/i&gt;', $html);
        self::assertStringNotContainsString('<i>Desktop</i>', $html);
        self::assertStringContainsString('Sinds', $html);
        self::assertStringContainsString('Laatst gebruikt', $html);
        self::assertStringContainsString('Intrekken', $html);
        // the other user's connection (another client, host only: not cached) is not listed
        self::assertStringNotContainsString('other-client', $html);
        self::assertStringNotContainsString('Alle verbindingen', $html);
    }

    /**
     * @test
     */
    public function testClientWithoutCachedMetadataShowsHost(): void
    {
        $this->seed('at-own', 'editor', self::OTHER_CLIENT);
        $this->login('editor');

        $html = (string)$this->page()->getBody();

        self::assertStringContainsString('claude.ai', $html);
        self::assertStringContainsString('Intrekken', $html);
    }

    /**
     * @test
     */
    public function testEnglishEditorGetsEnglishTexts(): void
    {
        $this->seed('at-own', 'editor-en');
        $this->login('editor-en');

        $html = (string)$this->page()->getBody();

        self::assertStringContainsString('Add custom connector', $html);
        self::assertStringContainsString('Revoke', $html);
        self::assertStringContainsString('Last used', $html);
        self::assertStringNotContainsString('Intrekken', $html);
    }

    /**
     * @test
     */
    public function testEditorRevokeOnlyAffectsOwnTokens(): void
    {
        $this->seed('at-own', 'editor');
        $this->seed('at-own-other-client', 'editor', self::OTHER_CLIENT);
        $this->seed('at-foreign', 'other');
        $this->login('editor');
        $forms = array_values(array_filter($this->forms((string)$this->page()->getBody()), fn ($f) => stripos($f['action'], 'action%5D=revoke') !== false));
        self::assertCount(2, $forms);
        $own = array_values(array_filter($forms, fn ($f) => in_array(self::CLIENT_ID, $f['fields'], true)))[0];

        // an attacker-supplied account identifier is ignored: the account comes from the security context
        $response = $this->postForm($own, ['moduleArguments' => ['accountIdentifier' => 'other']]);

        self::assertContains($response->getStatusCode(), [302, 303], substr((string)$response->getBody(), 0, 1500));
        self::assertTrue($this->accessRevoked('at-own'));
        self::assertTrue($this->refreshRevoked('rt-at-own'));
        self::assertFalse($this->accessRevoked('at-own-other-client'));
        self::assertFalse($this->accessRevoked('at-foreign'), 'another user, same client');
        self::assertFalse($this->refreshRevoked('rt-at-foreign'));
    }

    /**
     * @test
     */
    public function testRevokeRequiresCsrfToken(): void
    {
        $this->seed('at-own', 'editor');
        $this->login('editor');
        $form = array_values(array_filter($this->forms((string)$this->page()->getBody()), fn ($f) => stripos($f['action'], 'action%5D=revoke') !== false))[0];
        unset($form['fields']['__csrfToken']);

        $response = $this->postForm($form);

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($this->accessRevoked('at-own'));
    }

    /**
     * @test
     */
    public function testRevokeIsNotPossibleWithGet(): void
    {
        $this->seed('at-own', 'editor');
        $this->login('editor');

        $this->send('GET', self::MODULE . '?moduleArguments%5B%40action%5D=revoke&moduleArguments%5BclientId%5D=' . rawurlencode(self::CLIENT_ID));

        self::assertFalse($this->accessRevoked('at-own'));
    }

    /**
     * @test
     */
    public function testEditorCannotOpenAdmin(): void
    {
        $this->seed('at-own', 'editor');
        $this->seed('at-foreign', 'other');
        $this->login('editor');

        self::assertSame(403, $this->page('admin')->getStatusCode());

        // and cannot revoke someone else's connection through adminRevoke, not even with a valid CSRF token
        $form = $this->forms((string)$this->page()->getBody())[0];
        $body = [];
        parse_str(http_build_query(['__csrfToken' => $form['fields']['__csrfToken'], 'moduleArguments' => ['accountIdentifier' => 'other', 'clientId' => self::CLIENT_ID]]), $body);
        $response = $this->send('POST', self::MODULE . '?moduleArguments%5B%40action%5D=adminRevoke', $body);
        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($this->accessRevoked('at-foreign'));
    }

    /**
     * @test
     */
    public function testAdministratorSeesAndRevokesAllConnections(): void
    {
        $this->seed('at-editor', 'editor');
        $this->seed('at-other', 'other', self::OTHER_CLIENT);
        $this->login('admin');

        $response = $this->page('admin');
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        self::assertStringContainsString('editor', $html);
        self::assertStringContainsString('other', $html);
        $forms = array_values(array_filter($this->forms($html), fn ($f) => stripos($f['action'], 'adminrevoke') !== false));
        self::assertCount(2, $forms);
        $editorForm = array_values(array_filter($forms, fn ($f) => in_array('editor', $f['fields'], true)))[0];

        $response = $this->postForm($editorForm);

        self::assertContains($response->getStatusCode(), [302, 303], substr((string)$response->getBody(), 0, 1500));
        self::assertTrue($this->accessRevoked('at-editor'));
        self::assertTrue($this->refreshRevoked('rt-at-editor'));
        self::assertFalse($this->accessRevoked('at-other'));
    }

    /**
     * @test
     */
    public function testModuleHiddenWithoutRole(): void
    {
        $this->login('plain');

        self::assertSame(403, $this->page()->getStatusCode());
        self::assertStringNotContainsString('aiassistant', $this->menuPage());
    }

    /**
     * @test
     */
    public function testModuleIsInTheMenuForEditorAccess(): void
    {
        $this->login('editor');

        self::assertStringContainsString('neos/management/aiassistant', $this->menuPage());
    }

    /**
     * @test
     */
    public function testDisabledShowsNoticeInsteadOfUrl(): void
    {
        $this->login('editor');
        $this->useSettings(['enabled' => false] + $this->originalSettings);

        $response = $this->page();
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        self::assertStringContainsString('niet ingeschakeld', $html);
        self::assertStringNotContainsString('https://neos.test/neos/mcp/server', $html);
        self::assertStringNotContainsString('claude mcp add', $html);
    }

    /**
     * @test
     */
    public function testMisconfiguredShowsNoticeInsteadOfUrl(): void
    {
        $this->login('editor');
        $settings = $this->originalSettings;
        $settings['oauth']['privateKey'] = '';
        $this->useSettings($settings);

        $response = $this->page();
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        self::assertStringContainsString('niet volledig ingesteld', $html);
        self::assertStringNotContainsString('https://neos.test/neos/mcp/server', $html);
    }

    /**
     * @test
     */
    public function testAdministratorWithoutRoleSeesNoConnectSectionAndNoOwnConnections(): void
    {
        $this->seed('at-admin', 'admin');
        $this->login('admin');

        $response = $this->page();
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        // the overview of all connections stays reachable
        self::assertStringContainsString('Alle verbindingen', $html);
        // but no connector URL, no instructions and no "Your connections"
        self::assertStringNotContainsString('https://neos.test/neos/mcp/server', $html);
        self::assertStringNotContainsString('claude mcp add', $html);
        self::assertStringNotContainsString('Je verbindingen', $html);
        self::assertStringNotContainsString('Intrekken', $html);
    }

    /**
     * @test
     */
    public function testUnusableKeyShowsMisconfiguredNotice(): void
    {
        $this->login('editor');
        $settings = $this->originalSettings;
        // the public key in the private slot: present, but not usable
        $settings['oauth']['privateKey'] = $settings['oauth']['publicKey'];
        $this->useSettings($settings);

        $response = $this->page();
        $html = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode(), substr($html, 0, 1500));
        self::assertStringContainsString('niet volledig ingesteld', $html);
        self::assertStringNotContainsString('https://neos.test/neos/mcp/server', $html);
    }
}
