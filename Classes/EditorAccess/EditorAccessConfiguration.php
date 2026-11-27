<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess;

use Neos\Flow\Annotations as Flow;

/**
 * Typed view on the `UpAssist.Neos.Mcp.editorAccess` settings.
 *
 * @Flow\Scope("singleton")
 */
class EditorAccessConfiguration
{
    public const RESOURCE_PATH = '/neos/mcp/server';

    /**
     * @var array<string, mixed>
     */
    private array $settings = [];

    /**
     * @param array<string, mixed> $editorAccessSettings
     */
    public static function fromSettings(array $editorAccessSettings): self
    {
        $configuration = new self();
        $configuration->settings = $editorAccessSettings;
        return $configuration;
    }

    /**
     * @Flow\InjectConfiguration(path="editorAccess", package="UpAssist.Neos.Mcp")
     * @var array<string, mixed>|null
     */
    protected $injectedSettings;

    public function initializeObject(): void
    {
        if (is_array($this->injectedSettings)) {
            $this->settings = $this->injectedSettings;
        }
    }

    public function isEnabled(): bool
    {
        return ($this->settings['enabled'] ?? false) === true;
    }

    /**
     * @throws EditorAccessMisconfigured
     */
    public function assertComplete(): void
    {
        $missing = [];
        if (!$this->hasValidResourceUrl()) {
            $missing[] = 'resourceUrl';
        }
        foreach (['privateKey', 'publicKey', 'encryptionKey'] as $key) {
            if ($this->string($this->oauth()[$key] ?? null) === '') {
                $missing[] = 'oauth.' . $key;
            }
        }
        if ($missing !== []) {
            throw new EditorAccessMisconfigured($missing);
        }
    }

    /**
     * Complete AND usable: the keys parse and belong together (see EditorAccessReadiness). What every entry point of
     * Editor access checks before it does anything, so that unusable keys give a 503 and never a 500.
     *
     * @throws EditorAccessMisconfigured
     */
    public function assertReady(): void
    {
        EditorAccessReadiness::assertReady($this);
    }

    public function resourceUrl(): string
    {
        return $this->string($this->settings['resourceUrl'] ?? null);
    }

    /**
     * Scheme and host of the resource URL, without path and trailing slash.
     */
    public function issuer(): string
    {
        $parts = parse_url($this->resourceUrl());
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        return $parts['scheme'] . '://' . $parts['host'];
    }

    public function accessTokenTtl(): int
    {
        return (int)($this->oauth()['accessTokenTtl'] ?? 3600);
    }

    public function refreshTokenTtl(): int
    {
        return (int)($this->oauth()['refreshTokenTtl'] ?? 2592000);
    }

    /**
     * @return list<string>
     */
    public function allowedClientMetadataHosts(): array
    {
        return $this->stringList($this->oauth()['allowedClientMetadataHosts'] ?? ['claude.ai']);
    }

    /**
     * @return list<string>
     */
    public function allowedRedirectUris(): array
    {
        return $this->stringList($this->oauth()['allowedRedirectUris'] ?? ['https://claude.ai/api/mcp/auth_callback']);
    }

    public function allowLoopbackRedirects(): bool
    {
        return ($this->oauth()['allowLoopbackRedirects'] ?? true) === true;
    }

    public function entityCrudEnabled(): bool
    {
        $tools = $this->settings['tools'] ?? [];
        return is_array($tools) && ($tools['entityCrud'] ?? false) === true;
    }

    public function privateKey(): string
    {
        return $this->string($this->oauth()['privateKey'] ?? null);
    }

    public function publicKey(): string
    {
        return $this->string($this->oauth()['publicKey'] ?? null);
    }

    public function encryptionKey(): string
    {
        return $this->string($this->oauth()['encryptionKey'] ?? null);
    }

    /**
     * `https://<host>/neos/mcp/server`: Claude only connects over HTTPS on port 443, the path is the route of the MCP
     * server, and no userinfo, query or fragment (the URL is the OAuth resource identifier, RFC 9728/RFC 8707).
     */
    public function hasValidResourceUrl(): bool
    {
        $url = $this->resourceUrl();
        if ($url === '') {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['port'])
            && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['query']) && !isset($parts['fragment'])
            && !str_contains($url, '?') && !str_contains($url, '#')
            && ($parts['path'] ?? '') === self::RESOURCE_PATH;
    }

    /**
     * @return array<string, mixed>
     */
    private function oauth(): array
    {
        $oauth = $this->settings['oauth'] ?? [];
        return is_array($oauth) ? $oauth : [];
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(array_map(fn ($v) => $this->string($v), $value), fn ($v) => $v !== ''));
    }
}
