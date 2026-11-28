<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\Mcp;

use Neos\Flow\I18n\Translator;
use Neos\Flow\Security\Account;
use Neos\Flow\Tests\UnitTestCase;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\UserPreferences;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\EditorContext;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Instructions;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\PublishChangesTool;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\SyncWorkspaceTool;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\ToolRegistry;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;
use UpAssist\Neos\Mcp\Service\Content\PublishService;

/**
 * neos_sync_workspace exists only where PublishService::supportsSync() is true (Neos 9). On Neos 8 (supportsSync()
 * false) it is not offered, has no scope entry, and neither the instructions nor the description of
 * neos_publish_changes mention it. Line-agnostic: runs on both branches.
 */
class SyncToolRegistrationTest extends UnitTestCase
{
    private const PUBLISH_SYNC_SENTENCE = 'If publishing fails because the AI workspace conflicts with changes published to live in the meantime, call neos_sync_workspace.';

    /**
     * @test
     */
    public function testSyncToolNotOfferedOnNeos8(): void
    {
        $registry = $this->registry(supportsSync: false);
        $context = $this->context();

        self::assertNotContains(SyncWorkspaceTool::class, $registry->toolClassesFor($context));
        self::assertArrayNotHasKey('neos_sync_workspace', $registry->requiredScopes());
        self::assertStringNotContainsString('neos_sync_workspace', $this->publishTool($context, supportsSync: false)->definition()->description ?? '');
        self::assertStringNotContainsString('neos_sync_workspace', $this->instructions(supportsSync: false)->forContext($context));
    }

    /**
     * @test
     */
    public function syncToolOfferedWhereSyncIsSupported(): void
    {
        $registry = $this->registry(supportsSync: true);
        $context = $this->context();

        $classes = $registry->toolClassesFor($context);
        self::assertContains(SyncWorkspaceTool::class, $classes);
        self::assertSame(PublishChangesTool::class, $classes[array_search(SyncWorkspaceTool::class, $classes, true) - 1], 'right after neos_publish_changes');
        self::assertSame(['neos:write'], $registry->requiredScopes()['neos_sync_workspace'] ?? null);
        self::assertStringEndsWith(' ' . self::PUBLISH_SYNC_SENTENCE, (string)$this->publishTool($context, supportsSync: true)->definition()->description);
        self::assertStringEndsWith(' [sync sentence]', $this->instructions(supportsSync: true)->forContext($context));
    }

    /**
     * @test
     */
    public function syncToolDefinition(): void
    {
        self::assertSame('neos_sync_workspace', SyncWorkspaceTool::name());
        self::assertSame('neos:write', SyncWorkspaceTool::requiredScope());
        self::assertSame(
            'Rebase the AI workspace onto its base. Without force a conflict changes nothing and lists the conflicting nodes. Use force only when the user explicitly asks for it, after naming the changes that will be lost.',
            SyncWorkspaceTool::description()
        );
        $schema = SyncWorkspaceTool::inputSchema();
        self::assertSame(['force'], array_keys($schema['properties']));
        self::assertSame('boolean', $schema['properties']['force']['type']);
        self::assertFalse($schema['additionalProperties']);
        self::assertArrayNotHasKey('workspace', $schema['properties']);
    }

    private function registry(bool $supportsSync): ToolRegistry
    {
        $registry = new ToolRegistry();
        $configuration = $this->createMock(EditorAccessConfiguration::class);
        $configuration->method('entityCrudEnabled')->willReturn(false);
        $this->inject($registry, 'configuration', $configuration);
        $this->inject($registry, 'permission', $this->createMock(EditorAccessPermission::class));
        $this->inject($registry, 'publishService', $this->publishService($supportsSync));
        return $registry;
    }

    private function publishTool(EditorContext $context, bool $supportsSync): PublishChangesTool
    {
        $tool = new PublishChangesTool($context);
        $this->inject($tool, 'publishService', $this->publishService($supportsSync));
        return $tool;
    }

    private function instructions(bool $supportsSync): Instructions
    {
        $instructions = new Instructions();
        $translator = $this->createMock(Translator::class);
        $translator->method('translateById')->willReturnCallback(static fn (string $id): string => match ($id) {
            'mcp.instructions' => '[instructions]',
            'mcp.instructions.sync' => '[sync sentence]',
            default => '[' . $id . ']',
        });
        $this->inject($instructions, 'translator', $translator);
        $this->inject($instructions, 'aiWorkspaceService', $this->createMock(AiWorkspaceService::class));
        $this->inject($instructions, 'publishService', $this->publishService($supportsSync));
        $this->inject($instructions, 'defaultInterfaceLanguage', 'en');
        return $instructions;
    }

    private function publishService(bool $supportsSync): PublishService
    {
        $publishService = $this->createMock(PublishService::class);
        $publishService->method('supportsSync')->willReturn($supportsSync);
        return $publishService;
    }

    private function context(): EditorContext
    {
        $account = $this->createMock(Account::class);
        $account->method('getAccountIdentifier')->willReturn('editor');
        $account->method('getRoles')->willReturn([]);
        $preferences = $this->createMock(UserPreferences::class);
        $preferences->method('getInterfaceLanguage')->willReturn('en');
        $user = $this->createMock(User::class);
        $user->method('getPreferences')->willReturn($preferences);
        return new EditorContext($account, $user, ['neos:read', 'neos:write', 'neos:publish']);
    }
}
