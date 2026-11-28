<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\CatchUpHook;

use Neos\ContentRepository\Core\Projection\CatchUpHook\CatchUpHookFactoryDependencies;
use Neos\ContentRepository\Core\Projection\CatchUpHook\CatchUpHookFactoryInterface;
use Neos\ContentRepository\Core\Projection\CatchUpHook\CatchUpHookInterface;
use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\AiWorkspaceRecords;

/**
 * Registered on the content graph projection of every content repository with preset "default" (Settings.yaml).
 */
class AiWorkspaceRecordCatchUpHookFactory implements CatchUpHookFactoryInterface
{
    /**
     * @Flow\Inject
     * @var AiWorkspaceRecords
     */
    protected $records;

    public function build(CatchUpHookFactoryDependencies $dependencies): CatchUpHookInterface
    {
        return new AiWorkspaceRecordCatchUpHook($dependencies->contentRepositoryId, $this->records);
    }
}
