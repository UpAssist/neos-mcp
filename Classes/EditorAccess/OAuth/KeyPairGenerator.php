<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Defuse\Crypto\Key;

/**
 * Creates the RSA key pair and the encryption key for the authorization server (used by `./flow mcp:generateKeys`).
 * Never overwrites existing key files unless told to.
 */
class KeyPairGenerator
{
    public const PRIVATE_FILE = 'private.key';
    public const PUBLIC_FILE = 'public.key';

    /**
     * Writes private.key (0600) and public.key (0644) into $directory (created 0700 when missing).
     *
     * @return array{privatePath: string, publicPath: string}
     * @throws \RuntimeException when a key file exists and $force is false, or when writing fails
     */
    public function generate(string $directory, bool $force = false, int $bits = 4096): array
    {
        $directory = rtrim($directory, '/');
        $privatePath = $directory . '/' . self::PRIVATE_FILE;
        $publicPath = $directory . '/' . self::PUBLIC_FILE;

        if (!$force) {
            foreach ([$privatePath, $publicPath] as $path) {
                if (file_exists($path)) {
                    throw new \RuntimeException(sprintf('%s already exists; refusing to overwrite it (use --force to replace the key pair)', $path), 1764150001);
                }
            }
        }
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory %s', $directory), 1764150002);
        }

        $resource = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($resource === false || !openssl_pkey_export($resource, $privatePem)) {
            throw new \RuntimeException('Cannot generate an RSA key pair (is the openssl extension available?)', 1764150003);
        }
        $details = openssl_pkey_get_details($resource);
        if ($details === false || !isset($details['key'])) {
            throw new \RuntimeException('Cannot export the public key', 1764150004);
        }

        // Create the private file with its final mode before the key material goes in.
        $this->write($privatePath, $privatePem, 0600);
        $this->write($publicPath, $details['key'], 0644);

        return ['privatePath' => $privatePath, 'publicPath' => $publicPath];
    }

    /**
     * A new random encryption key in the ASCII-safe Defuse format.
     */
    public function generateEncryptionKey(): string
    {
        return Key::createNewRandomKey()->saveToAsciiSafeString();
    }

    private function write(string $path, string $contents, int $mode): void
    {
        if (file_exists($path)) {
            unlink($path);
        }
        $old = umask(0077);
        try {
            if (file_put_contents($path, '') === false || !chmod($path, $mode) || file_put_contents($path, $contents) === false) {
                throw new \RuntimeException(sprintf('Cannot write %s', $path), 1764150005);
            }
        } finally {
            umask($old);
        }
        chmod($path, $mode);
    }
}
