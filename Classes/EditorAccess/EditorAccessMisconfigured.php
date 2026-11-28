<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess;

/**
 * Editor access is enabled but its settings are incomplete or invalid.
 *
 * `missing` names the settings (safe to show anywhere); `reasons` says per setting what is wrong with it, for the
 * diagnostics and the log. Neither ever holds key material or a file path.
 */
final class EditorAccessMisconfigured extends \RuntimeException
{
    /**
     * @param list<string> $missingKeys
     * @param array<string, string> $reasons per setting name
     */
    public function __construct(private readonly array $missingKeys, private readonly array $reasons = [])
    {
        $details = [];
        foreach ($missingKeys as $key) {
            $details[] = isset($reasons[$key]) ? $key . ' (' . $reasons[$key] . ')' : $key;
        }
        parent::__construct('Editor access is misconfigured, missing or invalid settings: ' . implode(', ', $details));
    }

    /**
     * @return list<string>
     */
    public function getMissingKeys(): array
    {
        return $this->missingKeys;
    }

    /**
     * @return array<string, string>
     */
    public function getReasons(): array
    {
        return $this->reasons;
    }
}
