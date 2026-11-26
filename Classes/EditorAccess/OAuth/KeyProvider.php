<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\CryptKey;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;

/**
 * Resolves the signing keys and the encryption key from the settings.
 *
 * A setting that starts with `-----BEGIN` is the key itself (PEM), anything else is a file path. A private key FILE must
 * not be readable by group or others (an inline key has no mode). The public key is public by design and not checked.
 * Error messages name the setting, never the key material.
 *
 * @Flow\Scope("singleton")
 */
class KeyProvider
{
    public function __construct(private readonly EditorAccessConfiguration $configuration)
    {
    }

    /**
     * @throws EditorAccessMisconfigured
     */
    public function privateKey(): CryptKey
    {
        return $this->cryptKey($this->configuration->privateKey(), 'oauth.privateKey', true);
    }

    /**
     * @throws EditorAccessMisconfigured
     */
    public function publicKey(): CryptKey
    {
        return $this->cryptKey($this->configuration->publicKey(), 'oauth.publicKey', false);
    }

    /**
     * The secret league uses to encrypt authorization codes and refresh tokens. A string, or the ASCII-safe form of a
     * Defuse key (what `./flow mcp:generateKeys` prints); the authorization server factory tells them apart.
     *
     * @throws EditorAccessMisconfigured
     */
    public function encryptionKey(): string
    {
        $key = $this->configuration->encryptionKey();
        if ($key === '') {
            throw new EditorAccessMisconfigured(['oauth.encryptionKey']);
        }
        return $key;
    }

    private function cryptKey(string $setting, string $settingName, bool $checkFileMode): CryptKey
    {
        if ($setting === '') {
            throw new EditorAccessMisconfigured([$settingName]);
        }
        $isInline = str_starts_with($setting, '-----BEGIN');
        if (!$isInline) {
            if (!is_file($setting) || !is_readable($setting)) {
                throw new EditorAccessMisconfigured([$settingName]);
            }
            if ($checkFileMode) {
                $mode = fileperms($setting);
                if ($mode === false || ($mode & 0044) !== 0) {
                    throw new EditorAccessMisconfigured([$settingName]);
                }
            }
        }
        try {
            // The mode was checked above (league's own check only raises a notice).
            return new CryptKey($setting, null, false);
        } catch (\LogicException) {
            throw new EditorAccessMisconfigured([$settingName]);
        }
    }
}
