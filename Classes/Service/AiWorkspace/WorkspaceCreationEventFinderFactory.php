<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\AiWorkspace;

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryDependencies;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryInterface;
use Neos\Flow\Annotations as Flow;

/**
 * @implements ContentRepositoryServiceFactoryInterface<WorkspaceCreationEventFinder>
 * @Flow\Proxy(false)
 */
final class WorkspaceCreationEventFinderFactory implements ContentRepositoryServiceFactoryInterface
{
    public function build(ContentRepositoryServiceFactoryDependencies $serviceFactoryDependencies): WorkspaceCreationEventFinder
    {
        return new WorkspaceCreationEventFinder($serviceFactoryDependencies->eventStore);
    }
}
