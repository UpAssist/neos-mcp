<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\CatchUpHook;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\CatchUpHook\AiWorkspaceRecordCatchUpHookFactory;

/**
 * The factory passes its AiWorkspaceRecords to the hook's typed constructor. A lazy injection is a DependencyProxy
 * until first use, so on Neos 9.0 and 9.1 building the content repository failed with a TypeError (for instance
 * `./flow nodetypes:show`). The injection must stay non-lazy.
 */
class AiWorkspaceRecordCatchUpHookFactoryTest extends UnitTestCase
{
    public function testRecordsAreInjectedEagerly(): void
    {
        $docComment = (string)(new \ReflectionProperty(AiWorkspaceRecordCatchUpHookFactory::class, 'records'))->getDocComment();

        self::assertMatchesRegularExpression('/@Flow\\\\Inject\(\s*lazy\s*=\s*false\s*\)/', $docComment);
    }
}
