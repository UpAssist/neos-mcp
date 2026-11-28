<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\Fixtures;

use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\AbstractTool;
use UpAssist\Neos\Mcp\Service\Content\ContentWriteService;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp\McpTestCase;

/**
 * @internal test double for ToolBehaviourTest: changes something, then fails
 *
 * Neos 9 version of the Neos 8 double (which changed a node in the unit of work without persisting): the content
 * repository commits every command at once, so the content services validate before the first command and the only
 * thing a failed call can leave in memory is Flow persistence. This double changes an asset in the unit of work, then
 * makes a write that fails: a page whose reference the content repository refuses (the root node), which used to be
 * created before the reference was set.
 */
class HalfWritingTestTool extends AbstractTool
{
    /**
     * @Flow\Inject
     * @var ContentWriteService
     */
    protected $contentWriteService;

    /**
     * @Flow\Inject
     * @var AssetRepository
     */
    protected $assetRepository;

    public static bool $changed = false;

    public static string $assetIdentifier = '';

    public static function name(): string
    {
        return 'test_half_writing';
    }

    public static function description(): string
    {
        return 'Half writes.';
    }

    public static function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    protected function run(array $arguments): array
    {
        $asset = $this->assetRepository->findByIdentifier(self::$assetIdentifier);
        if (!$asset instanceof AssetInterface) {
            throw new \RuntimeException('fixture asset missing');
        }
        $asset->setTitle('Half written');
        $this->assetRepository->update($asset);
        self::$changed = true;
        return $this->contentWriteService->createDocumentNode(
            $this->aiWorkspaceName(),
            McpTestCase::SITE_ID,
            McpTestCase::PAGE_TYPE,
            ['title' => 'Half written', 'relatedPage' => McpTestCase::SITES_ROOT_ID],
            'half-written'
        );
    }
}
