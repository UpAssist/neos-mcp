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
     * Not lazy: the hook's constructor takes an AiWorkspaceRecords, and a lazy injection is a DependencyProxy until
     * first use (a TypeError whenever the content repository is built before anything else used the records, for
     * instance in `./flow nodetypes:show` on Neos 9.0 and 9.1).
     *
     * @Flow\Inject(lazy=false)
     * @var AiWorkspaceRecords
     */
    protected $records;

    public function build(CatchUpHookFactoryDependencies $dependencies): CatchUpHookInterface
    {
        return new AiWorkspaceRecordCatchUpHook($dependencies->contentRepositoryId, $this->records);
    }
}
