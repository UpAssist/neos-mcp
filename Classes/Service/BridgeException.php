<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service;

/**
 * An operation of the content services cannot be carried out. Carries the HTTP status code the
 * REST bridge answers with; callers without HTTP (MCP tools) use the message only.
 */
class BridgeException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $details extra keys of the REST error body, next to "error"
     */
    public function __construct(
        private readonly int $statusCode,
        string $message,
        private readonly array $details = [],
        private readonly ?string $statusText = null,
    ) {
        parent::__construct($message, $statusCode);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getStatusText(): ?string
    {
        return $this->statusText;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
