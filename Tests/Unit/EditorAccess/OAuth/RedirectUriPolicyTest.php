<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\OAuth;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\RedirectUriPolicy;

class RedirectUriPolicyTest extends UnitTestCase
{
    private function policy(array $oauth = []): RedirectUriPolicy
    {
        return new RedirectUriPolicy(EditorAccessConfiguration::fromSettings(['oauth' => $oauth]));
    }

    public static function allowedUris(): array
    {
        return [
            'claude.ai' => ['https://claude.ai/api/mcp/auth_callback'],
            'localhost' => ['http://localhost:3118/callback'],
            'loopback ip' => ['http://127.0.0.1:1/callback'],
            'max port' => ['http://127.0.0.1:65535/callback'],
        ];
    }

    /**
     * @dataProvider allowedUris
     */
    public function testAllowsKnownUris(string $uri): void
    {
        self::assertTrue($this->policy()->isAllowed($uri));
    }

    public static function rejectedUris(): array
    {
        return [
            'localhost suffix host' => ['http://localhost.evil.com:80/callback'],
            'userinfo' => ['http://user@127.0.0.1:5/callback'],
            'userinfo trick' => ['http://localhost:5@evil.com/callback'],
            'host suffix' => ['https://claude.ai.evil.com/api/mcp/auth_callback'],
            'host prefix' => ['https://evilclaude.ai/api/mcp/auth_callback'],
            'dot segments' => ['https://claude.ai/api/mcp/auth_callback/../x'],
            'dot segments loopback' => ['http://localhost:3118/callback/../callback'],
            'ipv6 loopback' => ['http://[::1]:5/callback'],
            'https loopback' => ['https://localhost:3118/callback'],
            'loopback query' => ['http://localhost:3118/callback?x=1'],
            'loopback other path' => ['http://localhost:3118/other'],
            'loopback path prefix' => ['http://localhost:3118/callback/extra'],
            'loopback trailing slash' => ['http://localhost:3118/callback/'],
            'loopback no port' => ['http://localhost/callback'],
            'loopback empty port' => ['http://localhost:/callback'],
            'loopback non numeric port' => ['http://localhost:abc/callback'],
            'loopback port zero' => ['http://localhost:0/callback'],
            'loopback port too high' => ['http://localhost:65536/callback'],
            'loopback fragment' => ['http://localhost:3118/callback#x'],
            'loopback empty query' => ['http://localhost:3118/callback?'],
            'loopback empty fragment' => ['http://localhost:3118/callback#'],
            'loopback uppercase host' => ['http://LOCALHOST:3118/callback'],
            'allowed with query' => ['https://claude.ai/api/mcp/auth_callback?x=1'],
            'allowed with fragment' => ['https://claude.ai/api/mcp/auth_callback#x'],
            'allowed with trailing slash' => ['https://claude.ai/api/mcp/auth_callback/'],
            'allowed with port' => ['https://claude.ai:444/api/mcp/auth_callback'],
            'allowed over http' => ['http://claude.ai/api/mcp/auth_callback'],
            'allowed wrong case' => ['https://claude.ai/api/mcp/AUTH_CALLBACK'],
            'leading space' => [' https://claude.ai/api/mcp/auth_callback'],
            'trailing newline' => ["https://claude.ai/api/mcp/auth_callback\n"],
            'backslash' => ['http://localhost:3118\\@evil.com/callback'],
            'empty' => [''],
            'garbage' => ['not a uri'],
            'javascript' => ['javascript:alert(1)'],
            'custom scheme' => ['claude://callback'],
            'other loopback address' => ['http://127.0.0.2:3118/callback'],
            'zero address' => ['http://0.0.0.0:3118/callback'],
        ];
    }

    /**
     * @dataProvider rejectedUris
     */
    public function testRejectsLookalikesAndUnsafeUris(string $uri): void
    {
        self::assertFalse($this->policy()->isAllowed($uri));
    }

    public function testLoopbackCanBeDisabled(): void
    {
        $policy = $this->policy(['allowLoopbackRedirects' => false]);
        self::assertFalse($policy->isAllowed('http://localhost:3118/callback'));
        self::assertTrue($policy->isAllowed('https://claude.ai/api/mcp/auth_callback'));
    }

    public function testLoopbackDisabledByStringFalse(): void
    {
        self::assertFalse($this->policy(['allowLoopbackRedirects' => 'false'])->isAllowed('http://localhost:3118/callback'));
    }

    public function testConfiguredExactUrisAreAllowedAndOthersAreNot(): void
    {
        $policy = $this->policy(['allowedRedirectUris' => ['https://app.example.com/cb']]);
        self::assertTrue($policy->isAllowed('https://app.example.com/cb'));
        self::assertFalse($policy->isAllowed('https://app.example.com/cb/'));
        self::assertFalse($policy->isAllowed('https://app.example.com/cb?x=1'));
        self::assertFalse($policy->isAllowed('https://claude.ai/api/mcp/auth_callback'));
    }
}
