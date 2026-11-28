<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\AuthorizationServerFactory;

/**
 * The last line of OAuthController: the settings pass assertReady() (so neither the middleware nor initializeAction
 * answers), but the action body runs into EditorAccessMisconfigured. The authorize page then shows the Unavailable
 * page, the endpoints Claude calls server to server get the JSON error; both 503, never a 500.
 *
 * Same file on the Neos 8 line and the Neos 9 line.
 */
class GuardedActionTest extends OAuthFlowTestCase
{
    private ?object $originalFactory = null;

    public function setUp(): void
    {
        parent::setUp();
        $this->originalFactory = $this->objectManager->get(AuthorizationServerFactory::class);
        $factory = $this->createMock(AuthorizationServerFactory::class);
        $factory->method('create')->willThrowException(
            new EditorAccessMisconfigured(['oauth.privateKey'], ['oauth.privateKey' => 'became unreadable while the request ran'])
        );
        $this->objectManager->setInstance(AuthorizationServerFactory::class, $factory);
    }

    public function tearDown(): void
    {
        if ($this->originalFactory !== null) {
            $this->objectManager->setInstance(AuthorizationServerFactory::class, $this->originalFactory);
        }
        parent::tearDown();
    }

    /**
     * @test
     */
    public function htmlActionShowsTheUnavailablePage(): void
    {
        $this->login('editor');
        $response = $this->send('GET', $this->authorizeUri());

        $body = (string)$response->getBody();
        self::assertSame(503, $response->getStatusCode(), substr($body, 0, 1500));
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertStringContainsString('./flow mcp:checkEditorAccess', $body);
        self::assertStringNotContainsString('became unreadable', $body);
        $this->assertNoCodeAnywhere($response);
    }

    /**
     * @test
     */
    public function jsonActionAnswersTheMisconfiguredError(): void
    {
        $response = $this->send('POST', 'neos/mcp/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => 'x',
            'client_id' => self::CLIENT_ID,
        ], false);

        $body = (string)$response->getBody();
        self::assertSame(503, $response->getStatusCode(), substr($body, 0, 1500));
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame(
            ['error' => 'editor_access_misconfigured', 'missing' => ['oauth.privateKey']],
            json_decode($body, true, 512, JSON_THROW_ON_ERROR)
        );
    }
}
