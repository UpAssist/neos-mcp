<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\OAuth;

use Defuse\Crypto\Key;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyPairGenerator;

class KeyPairGeneratorTest extends UnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/mcp-keygen-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/keys/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir . '/keys')) {
            rmdir($this->dir . '/keys');
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    /**
     * @test
     */
    public function writesAKeyPairWithRestrictedModes(): void
    {
        $result = (new KeyPairGenerator())->generate($this->dir . '/keys', false, 2048);

        self::assertSame($this->dir . '/keys/private.key', $result['privatePath']);
        self::assertSame(0600, fileperms($result['privatePath']) & 0777);
        self::assertSame(0644, fileperms($result['publicPath']) & 0777);
        self::assertSame(0700, fileperms($this->dir . '/keys') & 0777);

        $signature = '';
        openssl_sign('payload', $signature, (string)file_get_contents($result['privatePath']), OPENSSL_ALGO_SHA256);
        self::assertSame(1, openssl_verify('payload', $signature, (string)file_get_contents($result['publicPath']), OPENSSL_ALGO_SHA256));
    }

    /**
     * @test
     */
    public function refusesToOverwriteExistingKeys(): void
    {
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/private.key', 'precious');

        try {
            (new KeyPairGenerator())->generate($this->dir, false, 2048);
            self::fail('expected exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('--force', $e->getMessage());
        }
        self::assertSame('precious', file_get_contents($this->dir . '/private.key'));
        self::assertFileDoesNotExist($this->dir . '/public.key');
    }

    /**
     * @test
     */
    public function overwritesWithForceAndKeepsModes(): void
    {
        mkdir($this->dir, 0700);
        file_put_contents($this->dir . '/private.key', 'old');
        chmod($this->dir . '/private.key', 0644);

        (new KeyPairGenerator())->generate($this->dir, true, 2048);

        self::assertStringContainsString('PRIVATE KEY', (string)file_get_contents($this->dir . '/private.key'));
        self::assertSame(0600, fileperms($this->dir . '/private.key') & 0777);
    }

    /**
     * @test
     */
    public function encryptionKeyIsAValidDefuseKey(): void
    {
        $key = (new KeyPairGenerator())->generateEncryptionKey();

        self::assertInstanceOf(Key::class, Key::loadFromAsciiSafeString($key));
    }
}
