<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess;

use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Key;

/**
 * The one readiness check of Editor access: the settings are complete (EditorAccessConfiguration::assertComplete())
 * AND the keys are usable, so that a request never gets as far as a 500 because of a key.
 *
 * - oauth.privateKey: a readable PEM (inline, or a file that group and others cannot read), parsed by openssl as an
 *   RSA private key;
 * - oauth.publicKey: a readable PEM, parsed by openssl as an RSA public key, and the public half of the private key;
 * - oauth.encryptionKey: the ASCII-safe Defuse key `mcp:generateKeys` prints, or a password of at least 32 characters.
 *
 * Used through EditorAccessConfiguration::assertReady() by the availability middleware, the MCP endpoint, the OAuth
 * controller, the backend module and `mcp:checkEditorAccess`, so they all decide the same. Final and without
 * annotations on purpose: Flow does not proxy it, so it can be used anywhere with `new`/static calls.
 *
 * The result is remembered per settings (and per key file's stat), so the keys are parsed once per process and
 * configuration, not on every request.
 */
final class EditorAccessReadiness
{
    public const MIN_ENCRYPTION_KEY_LENGTH = 32;

    /**
     * @var array<string, array<string, string>> fingerprint => problems
     */
    private static array $results = [];

    /**
     * @throws EditorAccessMisconfigured
     */
    public static function assertReady(EditorAccessConfiguration $configuration): void
    {
        $configuration->assertComplete();
        $problems = self::keyProblems($configuration);
        if ($problems !== []) {
            throw new EditorAccessMisconfigured(array_keys($problems), $problems);
        }
    }

    /**
     * What is wrong with the keys, per setting name (empty: all usable). Never mentions key material or paths.
     *
     * @return array<string, string>
     */
    public static function keyProblems(EditorAccessConfiguration $configuration): array
    {
        $fingerprint = self::fingerprint($configuration);
        if (isset(self::$results[$fingerprint])) {
            return self::$results[$fingerprint];
        }
        if (count(self::$results) > 32) {
            self::$results = [];
        }
        return self::$results[$fingerprint] = self::check($configuration);
    }

    /**
     * The PEM of a key setting: the setting itself when it starts with `-----BEGIN`, else the contents of the file it
     * names. A private key file must not be readable by group or others.
     *
     * @throws EditorAccessMisconfigured
     */
    public static function loadPem(string $setting, string $settingName, bool $isPrivate): string
    {
        if ($setting === '') {
            throw new EditorAccessMisconfigured([$settingName], [$settingName => 'not set']);
        }
        if (str_starts_with($setting, '-----BEGIN')) {
            if (str_contains($setting, '\n')) {
                throw new EditorAccessMisconfigured([$settingName], [$settingName => 'inline PEM contains a literal "\n" instead of line breaks (quote the value in .env, or use a key file)']);
            }
            return $setting;
        }
        if (!is_file($setting) || !is_readable($setting)) {
            throw new EditorAccessMisconfigured([$settingName], [$settingName => 'not inline PEM, and no readable file at the configured path']);
        }
        if ($isPrivate) {
            $mode = fileperms($setting);
            if ($mode === false || ($mode & 0044) !== 0) {
                throw new EditorAccessMisconfigured([$settingName], [$settingName => sprintf('key file has mode %s, it may not be readable by group or others (use 0600)', $mode === false ? 'unknown' : sprintf('%04o', $mode & 0777))]);
            }
        }
        $contents = file_get_contents($setting);
        if (!is_string($contents) || trim($contents) === '') {
            throw new EditorAccessMisconfigured([$settingName], [$settingName => 'key file is empty or cannot be read']);
        }
        return $contents;
    }

    /**
     * @return array<string, string>
     */
    private static function check(EditorAccessConfiguration $configuration): array
    {
        $problems = [];
        $privateDetails = null;
        $publicDetails = null;

        try {
            $pem = self::loadPem($configuration->privateKey(), 'oauth.privateKey', true);
            $key = @openssl_pkey_get_private($pem);
            $details = $key !== false ? openssl_pkey_get_details($key) : false;
            if ($details === false) {
                $problems['oauth.privateKey'] = 'is not a PEM private key that openssl can read (a public key, a passphrase-protected key or malformed PEM)';
            } elseif (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                $problems['oauth.privateKey'] = 'is not an RSA key (tokens are signed with RS256)';
            } else {
                $privateDetails = $details;
            }
        } catch (EditorAccessMisconfigured $exception) {
            $problems += $exception->getReasons();
        }

        try {
            $pem = self::loadPem($configuration->publicKey(), 'oauth.publicKey', false);
            $key = str_contains($pem, 'PRIVATE KEY-----') ? false : @openssl_pkey_get_public($pem);
            $details = $key !== false ? openssl_pkey_get_details($key) : false;
            if ($details === false) {
                $problems['oauth.publicKey'] = 'is not a PEM public key that openssl can read (a private key or malformed PEM)';
            } elseif (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                $problems['oauth.publicKey'] = 'is not an RSA key (tokens are signed with RS256)';
            } else {
                $publicDetails = $details;
            }
        } catch (EditorAccessMisconfigured $exception) {
            $problems += $exception->getReasons();
        }

        // openssl keeps an error queue; leave nothing behind for the signer
        while (openssl_error_string() !== false) {
        }

        if ($privateDetails !== null && $publicDetails !== null && ($privateDetails['key'] ?? null) !== ($publicDetails['key'] ?? '')) {
            $problems['oauth.publicKey'] = 'does not belong to oauth.privateKey (not the same key pair)';
        }

        $encryptionKey = $configuration->encryptionKey();
        if ($encryptionKey === '') {
            $problems['oauth.encryptionKey'] = 'not set';
        } elseif (str_starts_with($encryptionKey, 'def0')) {
            try {
                Key::loadFromAsciiSafeString($encryptionKey);
            } catch (CryptoException) {
                $problems['oauth.encryptionKey'] = 'looks like a Defuse key but cannot be loaded (truncated or damaged? generate one with mcp:generateKeys)';
            }
        } elseif (strlen($encryptionKey) < self::MIN_ENCRYPTION_KEY_LENGTH) {
            $problems['oauth.encryptionKey'] = sprintf('is shorter than %d characters (use the key mcp:generateKeys prints)', self::MIN_ENCRYPTION_KEY_LENGTH);
        }

        return $problems;
    }

    private static function fingerprint(EditorAccessConfiguration $configuration): string
    {
        $parts = [$configuration->privateKey(), $configuration->publicKey(), $configuration->encryptionKey()];
        foreach ([$configuration->privateKey(), $configuration->publicKey()] as $setting) {
            if ($setting !== '' && !str_starts_with($setting, '-----BEGIN')) {
                clearstatcache(true, $setting);
                $stat = @stat($setting);
                $parts[] = is_array($stat) ? implode(':', [$stat['ino'], $stat['mode'], $stat['size'], $stat['mtime'], $stat['ctime']]) : 'missing';
                $parts[] = is_readable($setting) ? 'r' : '-';
            }
        }
        return hash('sha256', serialize($parts));
    }
}
