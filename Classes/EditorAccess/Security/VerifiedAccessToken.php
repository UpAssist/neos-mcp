<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Security\Account;

/**
 * An access token that passed every check, with the editor's own (persisted) Neos account.
 */
final class VerifiedAccessToken
{
    /**
     * @param list<string> $scopes the scopes granted at consent, as stored for the token
     */
    public function __construct(
        public readonly string $tokenId,
        public readonly Account $account,
        public readonly string $clientId,
        public readonly array $scopes,
    ) {
    }
}
