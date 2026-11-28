<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Annotations as Flow;

/**
 * An access token that may not be used. The reason is one of the constants and is safe to send to the client
 * (it ends up in the `error_description` of the 401): it says what is wrong, never why internally.
 * Not proxied: its named constructors do `new self()`, and Flow 8.3's proxy subclass of a final class would make
 * that yield the unproxied parent, which then fails return and type hints.
 *
 * @Flow\Proxy(false)
 */
final class InvalidAccessToken extends \Exception
{
    public const EXPIRED = 'expired';
    public const REVOKED = 'revoked';
    public const INVALID = 'invalid';
    public const NO_ACCESS = 'no access';

    private function __construct(private readonly string $reason)
    {
        parent::__construct($reason, 1795700001);
    }

    public static function expired(): self
    {
        return new self(self::EXPIRED);
    }

    public static function revoked(): self
    {
        return new self(self::REVOKED);
    }

    public static function invalid(): self
    {
        return new self(self::INVALID);
    }

    public static function noAccess(): self
    {
        return new self(self::NO_ACCESS);
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
