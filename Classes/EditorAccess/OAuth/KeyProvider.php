<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use League\OAuth2\Server\CryptKey;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessReadiness;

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
            throw new EditorAccessMisconfigured(['oauth.encryptionKey'], ['oauth.encryptionKey' => 'not set']);
        }
        return $key;
    }

    private function cryptKey(string $setting, string $settingName, bool $isPrivate): CryptKey
    {
        // mode and readability are checked here (league's own mode check only raises a notice)
        $pem = EditorAccessReadiness::loadPem($setting, $settingName, $isPrivate);
        try {
            return new CryptKey($pem, null, false);
        } catch (\LogicException) {
            throw new EditorAccessMisconfigured([$settingName], [$settingName => 'league/oauth2-server cannot read this key']);
        }
    }
}
