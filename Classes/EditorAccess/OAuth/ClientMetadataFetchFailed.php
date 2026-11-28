<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Psr\Http\Client\ClientExceptionInterface;

class ClientMetadataFetchFailed extends \RuntimeException implements ClientExceptionInterface
{
}
