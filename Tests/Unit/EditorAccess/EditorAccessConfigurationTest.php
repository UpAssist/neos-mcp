<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;

class EditorAccessConfigurationTest extends UnitTestCase
{
    private function complete(array $override = []): array
    {
        return array_replace_recursive([
            'enabled' => true,
            'resourceUrl' => 'https://www.rwv.nl/neos/mcp/server',
            'oauth' => [
                'privateKey' => 'private',
                'publicKey' => 'public',
                'encryptionKey' => 'secret',
            ],
        ], $override);
    }

    public function testDisabledByDefault(): void
    {
        self::assertFalse(EditorAccessConfiguration::fromSettings([])->isEnabled());
    }

    public function testAssertCompleteListsMissingKeys(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings(['enabled' => true]);
        try {
            $configuration->assertComplete();
            self::fail('Expected EditorAccessMisconfigured');
        } catch (EditorAccessMisconfigured $e) {
            self::assertSame(
                ['resourceUrl', 'oauth.privateKey', 'oauth.publicKey', 'oauth.encryptionKey'],
                $e->getMissingKeys()
            );
        }
    }

    public function testEmptyStringsCountAsMissing(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings($this->complete([
            'resourceUrl' => '',
            'oauth' => ['privateKey' => '', 'publicKey' => '', 'encryptionKey' => ''],
        ]));
        try {
            $configuration->assertComplete();
            self::fail('Expected EditorAccessMisconfigured');
        } catch (EditorAccessMisconfigured $e) {
            self::assertCount(4, $e->getMissingKeys());
        }
    }

    public function testCompleteConfigurationPasses(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings($this->complete());
        $configuration->assertComplete();
        self::assertSame('private', $configuration->privateKey());
        self::assertSame('public', $configuration->publicKey());
        self::assertSame('secret', $configuration->encryptionKey());
    }

    public function testIssuerIsOriginOfResourceUrl(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings($this->complete());
        self::assertSame('https://www.rwv.nl', $configuration->issuer());
        self::assertSame('https://www.rwv.nl/neos/mcp/server', $configuration->resourceUrl());
    }

    /**
     * @dataProvider invalidResourceUrls
     */
    public function testRejectsNonHttpsResourceUrl(string $url): void
    {
        $configuration = EditorAccessConfiguration::fromSettings($this->complete(['resourceUrl' => $url]));
        try {
            $configuration->assertComplete();
            self::fail('Expected EditorAccessMisconfigured');
        } catch (EditorAccessMisconfigured $e) {
            self::assertSame(['resourceUrl'], $e->getMissingKeys());
        }
    }

    public static function invalidResourceUrls(): array
    {
        return [
            'http' => ['http://www.rwv.nl/neos/mcp/server'],
            'port' => ['https://x:8443/neos/mcp/server'],
            'garbage' => ['not a url'],
            'other path' => ['https://www.rwv.nl/mcp'],
            'trailing slash' => ['https://www.rwv.nl/neos/mcp/server/'],
            'no path' => ['https://www.rwv.nl'],
            'userinfo' => ['https://user:pass@www.rwv.nl/neos/mcp/server'],
            'user only' => ['https://user@www.rwv.nl/neos/mcp/server'],
            'query' => ['https://www.rwv.nl/neos/mcp/server?x=1'],
            'empty query' => ['https://www.rwv.nl/neos/mcp/server?'],
            'fragment' => ['https://www.rwv.nl/neos/mcp/server#x'],
        ];
    }

    public function testAcceptsTheMcpServerPathOnPort443(): void
    {
        self::assertTrue(EditorAccessConfiguration::fromSettings($this->complete(['resourceUrl' => 'https://www.rwv.nl/neos/mcp/server']))->hasValidResourceUrl());
    }

    public function testDefaults(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings([]);
        self::assertSame(3600, $configuration->accessTokenTtl());
        self::assertSame(2592000, $configuration->refreshTokenTtl());
        self::assertSame(['claude.ai'], $configuration->allowedClientMetadataHosts());
        self::assertSame(['https://claude.ai/api/mcp/auth_callback'], $configuration->allowedRedirectUris());
        self::assertTrue($configuration->allowLoopbackRedirects());
        self::assertFalse($configuration->entityCrudEnabled());
    }

    public function testReadsOverrides(): void
    {
        $configuration = EditorAccessConfiguration::fromSettings([
            'tools' => ['entityCrud' => true],
            'oauth' => [
                'accessTokenTtl' => '60',
                'refreshTokenTtl' => 120,
                'allowedClientMetadataHosts' => ['example.com'],
                'allowedRedirectUris' => ['https://example.com/cb'],
                'allowLoopbackRedirects' => false,
            ],
        ]);
        self::assertTrue($configuration->entityCrudEnabled());
        self::assertSame(60, $configuration->accessTokenTtl());
        self::assertSame(120, $configuration->refreshTokenTtl());
        self::assertSame(['example.com'], $configuration->allowedClientMetadataHosts());
        self::assertSame(['https://example.com/cb'], $configuration->allowedRedirectUris());
        self::assertFalse($configuration->allowLoopbackRedirects());
    }

    public function testLoopbackRedirectsAreOnByDefault(): void
    {
        self::assertTrue(EditorAccessConfiguration::fromSettings([])->allowLoopbackRedirects());
    }

    /**
     * @dataProvider nonTrueLoopbackValues
     */
    public function testLoopbackRedirectsOnlyOnForStrictBooleanTrue(mixed $value): void
    {
        $configuration = EditorAccessConfiguration::fromSettings(['oauth' => ['allowLoopbackRedirects' => $value]]);
        self::assertFalse($configuration->allowLoopbackRedirects());
    }

    public static function nonTrueLoopbackValues(): array
    {
        return [
            'false' => [false],
            'string false' => ['false'],
            'string 0' => ['0'],
            'string true' => ['true'],
            'int 1' => [1],
        ];
    }
}
