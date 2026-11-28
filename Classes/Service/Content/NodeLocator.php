<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\DimensionSelection;

/**
 * Finds nodes by path or identifier and resolves the "dimensions" argument.
 *
 * Neos 9 stub: the signatures are the service contract of Editor access (Tests/Fixtures/service-contract.json);
 * every operation answers 501 until the Neos 9 implementation lands.
 *
 * @Flow\Scope("singleton")
 */
class NodeLocator
{
    public function dimensionSelection(): DimensionSelection
    {
        self::notImplemented();
    }


    private static function notImplemented(): never
    {
        throw new BridgeException(501, 'Not implemented on Neos 9 yet', [], 'Not Implemented');
    }
}
