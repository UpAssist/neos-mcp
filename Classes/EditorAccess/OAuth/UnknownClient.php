<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

/**
 * The client_id is not a client we accept: not an allowed CIMD URL, unreachable, or an invalid document.
 */
class UnknownClient extends \RuntimeException
{
}
