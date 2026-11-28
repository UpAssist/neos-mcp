<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\OAuth;

use League\OAuth2\Server\CryptKey;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyProvider;

class KeyProviderTest extends UnitTestCase
{
    private const FIXTURES = __DIR__ . '/../../../Fixtures/Keys/';

    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $oauth
     */
    private function provider(array $oauth): KeyProvider
    {
        return new KeyProvider(EditorAccessConfiguration::fromSettings(['oauth' => $oauth]));
    }

    /**
     * Copies a fixture into a temp dir with the given mode (git checkouts make the fixtures 0644).
     */
    private function tempKey(string $fixture, int $mode): string
    {
        $dir = sys_get_temp_dir() . '/mcp-keyprovider-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $this->tempDirs[] = $dir;
        $path = $dir . '/' . $fixture;
        copy(self::FIXTURES . $fixture, $path);
        chmod($path, $mode);
        return $path;
    }

    /**
     * @test
     */
    public function testReadsInlineKey(): void
    {
        $private = trim((string)file_get_contents(self::FIXTURES . 'private.key'));
        $public = trim((string)file_get_contents(self::FIXTURES . 'public.key'));
        $provider = $this->provider(['privateKey' => $private, 'publicKey' => $public, 'encryptionKey' => 'secret']);

        self::assertInstanceOf(CryptKey::class, $provider->privateKey());
        self::assertSame($private, $provider->privateKey()->getKeyContents());
        self::assertSame($public, $provider->publicKey()->getKeyContents());
        self::assertSame('secret', $provider->encryptionKey());
    }

    /**
     * @test
     */
    public function testReadsKeyFile(): void
    {
        $private = $this->tempKey('private.key', 0600);
        $public = $this->tempKey('public.key', 0644);
        $provider = $this->provider(['privateKey' => $private, 'publicKey' => $public, 'encryptionKey' => 'secret']);

        self::assertSame(file_get_contents(self::FIXTURES . 'private.key'), $provider->privateKey()->getKeyContents());
        self::assertSame(file_get_contents(self::FIXTURES . 'public.key'), $provider->publicKey()->getKeyContents());
    }

    /**
     * @test
     */
    public function testAcceptsOwnerOnlyReadablePrivateKeyFile(): void
    {
        $private = $this->tempKey('private.key', 0400);
        $provider = $this->provider(['privateKey' => $private, 'publicKey' => 'x', 'encryptionKey' => 'secret']);

        self::assertNotSame('', $provider->privateKey()->getKeyContents());
    }

    /**
     * @test
     */
    public function testRejectsWorldReadableKeyFile(): void
    {
        $private = $this->tempKey('private.key', 0644);
        $provider = $this->provider(['privateKey' => $private, 'publicKey' => 'x', 'encryptionKey' => 'secret']);

        $this->expectException(EditorAccessMisconfigured::class);
        $provider->privateKey();
    }

    /**
     * @test
     */
    public function testRejectsGroupReadableKeyFile(): void
    {
        $private = $this->tempKey('private.key', 0640);
        $provider = $this->provider(['privateKey' => $private, 'publicKey' => 'x', 'encryptionKey' => 'secret']);

        $this->expectException(EditorAccessMisconfigured::class);
        $provider->privateKey();
    }

    /**
     * @test
     */
    public function testRejectsMissingKeyFile(): void
    {
        $provider = $this->provider(['privateKey' => '/nonexistent/private.key', 'publicKey' => '/nonexistent/public.key', 'encryptionKey' => 'secret']);

        try {
            $provider->privateKey();
            self::fail('expected exception');
        } catch (EditorAccessMisconfigured $e) {
            self::assertSame(['oauth.privateKey'], $e->getMissingKeys());
        }
        $this->expectException(EditorAccessMisconfigured::class);
        $provider->publicKey();
    }

    /**
     * @test
     */
    public function testRejectsGarbageInlineKeyWithoutLeakingIt(): void
    {
        $provider = $this->provider(['privateKey' => "-----BEGIN PRIVATE KEY-----\nnot a key\n-----END PRIVATE KEY-----", 'publicKey' => 'x', 'encryptionKey' => 'secret']);

        try {
            $provider->privateKey();
            self::fail('expected exception');
        } catch (EditorAccessMisconfigured $e) {
            self::assertStringNotContainsString('not a key', $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function testRejectsEmptySettings(): void
    {
        $provider = $this->provider([]);

        foreach (['privateKey', 'publicKey', 'encryptionKey'] as $method) {
            try {
                $provider->{$method}();
                self::fail($method . ' should throw');
            } catch (EditorAccessMisconfigured $e) {
                self::assertSame(['oauth.' . $method], $e->getMissingKeys());
            }
        }
    }
}
