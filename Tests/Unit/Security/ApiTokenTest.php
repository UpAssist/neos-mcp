<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Security;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Security\ApiToken;

/**
 * Developer access (REST bridge and entity endpoints) takes the API token from the Authorization header, or from the
 * X-MCP-Token header when nginx/PHP-FPM strips Authorization.
 */
class ApiTokenTest extends UnitTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_MCP_TOKEN']);
        parent::tearDown();
    }

    /**
     * @test
     */
    public function bearerTokenOfTheAuthorizationHeader(): void
    {
        self::assertSame('secret', ApiToken::fromRequest(new ServerRequest('GET', 'http://localhost/', ['Authorization' => 'Bearer secret'])));
    }

    /**
     * @test
     */
    public function xMcpTokenHeaderWhenThereIsNoAuthorizationHeader(): void
    {
        self::assertSame('secret', ApiToken::fromRequest(new ServerRequest('GET', 'http://localhost/', ['X-MCP-Token' => 'secret'])));
    }

    /**
     * @test
     */
    public function xMcpTokenOfTheServerVariablesWhenTheRequestHasNoHeader(): void
    {
        $_SERVER['HTTP_X_MCP_TOKEN'] = 'secret';
        self::assertSame('secret', ApiToken::fromRequest(new ServerRequest('GET', 'http://localhost/')));
    }

    /**
     * @test
     */
    public function authorizationHeaderWinsOverXMcpToken(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/', ['Authorization' => 'Bearer first', 'X-MCP-Token' => 'second']);
        self::assertSame('first', ApiToken::fromRequest($request));
    }

    /**
     * @test
     */
    public function noTokenIsAnEmptyString(): void
    {
        self::assertSame('', ApiToken::fromRequest(new ServerRequest('GET', 'http://localhost/')));
    }

    /**
     * @test
     */
    public function matchesOnlyTheConfiguredToken(): void
    {
        self::assertTrue(ApiToken::matches('secret', 'secret'));
        self::assertFalse(ApiToken::matches('secret', 'other'));
        self::assertFalse(ApiToken::matches('secret', ''));
    }

    /**
     * @test
     */
    public function noConfiguredTokenMatchesNothing(): void
    {
        self::assertFalse(ApiToken::matches(null, ''));
        self::assertFalse(ApiToken::matches('', ''));
        self::assertFalse(ApiToken::matches(null, 'secret'));
    }
}
