<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess;

/**
 * Editor access is enabled but its settings are incomplete or invalid.
 */
final class EditorAccessMisconfigured extends \RuntimeException
{
    /**
     * @param list<string> $missingKeys
     */
    public function __construct(private readonly array $missingKeys)
    {
        parent::__construct('Editor access is misconfigured, missing or invalid settings: ' . implode(', ', $missingKeys));
    }

    /**
     * @return list<string>
     */
    public function getMissingKeys(): array
    {
        return $this->missingKeys;
    }
}
