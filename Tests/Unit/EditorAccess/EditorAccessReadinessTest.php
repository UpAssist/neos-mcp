<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess;

use Defuse\Crypto\Key;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessReadiness;

class EditorAccessReadinessTest extends UnitTestCase
{
    private const FIXTURES = __DIR__ . '/../../Fixtures/Keys/';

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

    private static function fixture(string $name): string
    {
        return trim((string)file_get_contents(self::FIXTURES . $name));
    }

    private function configuration(array $oauth = []): EditorAccessConfiguration
    {
        return EditorAccessConfiguration::fromSettings([
            'enabled' => true,
            'resourceUrl' => 'https://www.rwv.nl/neos/mcp/server',
            'oauth' => $oauth + [
                'privateKey' => self::fixture('private.key'),
                'publicKey' => self::fixture('public.key'),
                'encryptionKey' => Key::createNewRandomKey()->saveToAsciiSafeString(),
            ],
        ]);
    }

    private function tempFile(string $contents, int $mode): string
    {
        $dir = sys_get_temp_dir() . '/mcp-readiness-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $this->tempDirs[] = $dir;
        $path = $dir . '/key.pem';
        file_put_contents($path, $contents);
        chmod($path, $mode);
        return $path;
    }

    /**
     * @return array<string, string>
     */
    private function problems(EditorAccessConfiguration $configuration): array
    {
        try {
            $configuration->assertReady();
            return [];
        } catch (EditorAccessMisconfigured $exception) {
            return $exception->getReasons() + array_fill_keys($exception->getMissingKeys(), '');
        }
    }

    public function testUsableInlineKeysAndDefuseKeyAreReady(): void
    {
        self::assertSame([], $this->problems($this->configuration()));
    }

    public function testUsableKeyFilesAreReady(): void
    {
        $configuration = $this->configuration([
            'privateKey' => $this->tempFile(self::fixture('private.key'), 0600),
            'publicKey' => $this->tempFile(self::fixture('public.key'), 0644),
        ]);
        self::assertSame([], $this->problems($configuration));
    }

    public function testLongPasswordIsAcceptedAsEncryptionKey(): void
    {
        self::assertSame([], $this->problems($this->configuration(['encryptionKey' => str_repeat('x', 32)])));
    }

    public function testPrivateKeyFileReadableByOthers(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => $this->tempFile(self::fixture('private.key'), 0644)]));
        self::assertSame(['oauth.privateKey'], array_keys($problems));
        self::assertStringContainsString('0644', $problems['oauth.privateKey']);
    }

    public function testPrivateKeyFileReadableByGroup(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => $this->tempFile(self::fixture('private.key'), 0640)]));
        self::assertSame(['oauth.privateKey'], array_keys($problems));
    }

    public function testMissingKeyFile(): void
    {
        $problems = $this->problems($this->configuration(['publicKey' => '/nonexistent/public.key']));
        self::assertSame(['oauth.publicKey'], array_keys($problems));
        self::assertStringNotContainsString('/nonexistent', $problems['oauth.publicKey']);
    }

    public function testLiteralBackslashNInInlinePem(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => str_replace("\n", '\n', self::fixture('private.key'))]));
        self::assertSame(['oauth.privateKey'], array_keys($problems));
        self::assertStringContainsString('\n', $problems['oauth.privateKey']);
    }

    public function testMalformedPem(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----"]));
        self::assertSame(['oauth.privateKey'], array_keys($problems));
    }

    public function testSwappedKeys(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => self::fixture('public.key'), 'publicKey' => self::fixture('private.key')]));
        self::assertSame(['oauth.privateKey', 'oauth.publicKey'], array_keys($problems));
    }

    public function testKeysOfDifferentPairs(): void
    {
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $otherPublic = openssl_pkey_get_details($other)['key'];

        $problems = $this->problems($this->configuration(['publicKey' => trim($otherPublic)]));
        self::assertSame(['oauth.publicKey'], array_keys($problems));
        self::assertStringContainsString('does not belong', $problems['oauth.publicKey']);
    }

    public function testDamagedDefuseKey(): void
    {
        $key = Key::createNewRandomKey()->saveToAsciiSafeString();
        $problems = $this->problems($this->configuration(['encryptionKey' => substr($key, 0, -4)]));
        self::assertSame(['oauth.encryptionKey'], array_keys($problems));
    }

    public function testShortEncryptionKey(): void
    {
        $problems = $this->problems($this->configuration(['encryptionKey' => 'secret']));
        self::assertSame(['oauth.encryptionKey'], array_keys($problems));
    }

    public function testMissingSettingsAreReportedBeforeTheKeysAreParsed(): void
    {
        $problems = $this->problems($this->configuration(['privateKey' => '', 'publicKey' => 'garbage']));
        self::assertSame(['oauth.privateKey'], array_keys($problems));
    }

    public function testAFixedKeyFileIsPickedUpAgain(): void
    {
        $path = $this->tempFile(self::fixture('private.key'), 0644);
        $configuration = $this->configuration(['privateKey' => $path]);
        self::assertNotSame([], $this->problems($configuration));

        chmod($path, 0600);
        self::assertSame([], $this->problems($configuration));
    }

    public function testReasonsNeverContainKeyMaterial(): void
    {
        $private = self::fixture('private.key');
        $problems = $this->problems($this->configuration(['privateKey' => str_replace("\n", '\n', $private), 'publicKey' => $private]));
        foreach ($problems as $reason) {
            self::assertStringNotContainsString('MII', $reason);
        }
        try {
            EditorAccessReadiness::assertReady($this->configuration(['publicKey' => $private]));
            self::fail('expected exception');
        } catch (EditorAccessMisconfigured $exception) {
            self::assertStringNotContainsString('MII', $exception->getMessage());
        }
    }
}
