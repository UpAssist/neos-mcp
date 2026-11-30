<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Security;

use Neos\ContentRepository\Core\CommandHandler\CommandInterface;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Security\PreviewAuthProvider;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * A preview token grants reading its own workspace, nothing more.
 */
class PreviewAuthProviderTest extends UnitTestCase
{
    private PreviewTokenService $previewTokenService;

    protected function setUp(): void
    {
        $this->previewTokenService = new PreviewTokenService();
    }

    private function provider(AuthProviderInterface $wrapped): PreviewAuthProvider
    {
        return new PreviewAuthProvider($wrapped, $this->previewTokenService);
    }

    /** @test */
    public function withoutActivePreviewEveryReadDecisionIsTheWrappedProviders(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $wrapped->expects(self::once())->method('canReadNodesFromWorkspace')->willReturn(Privilege::denied('no'));

        self::assertFalse($this->provider($wrapped)->canReadNodesFromWorkspace(WorkspaceName::fromString('mcp'))->granted);
    }

    /** @test */
    public function activePreviewGrantsReadingItsOwnWorkspace(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $wrapped->expects(self::never())->method('canReadNodesFromWorkspace');
        $this->previewTokenService->setActiveWorkspace('mcp');

        self::assertTrue($this->provider($wrapped)->canReadNodesFromWorkspace(WorkspaceName::fromString('mcp'))->granted);
    }

    /** @test */
    public function activePreviewDoesNotGrantReadingAnotherWorkspace(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $wrapped->expects(self::once())->method('canReadNodesFromWorkspace')->willReturn(Privilege::denied('no'));
        $this->previewTokenService->setActiveWorkspace('mcp');

        self::assertFalse($this->provider($wrapped)->canReadNodesFromWorkspace(WorkspaceName::fromString('user-admin'))->granted);
    }

    /** @test */
    public function activePreviewDoesNotGrantCommands(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $wrapped->expects(self::once())->method('canExecuteCommand')->willReturn(Privilege::denied('no'));
        $this->previewTokenService->setActiveWorkspace('mcp');

        self::assertFalse($this->provider($wrapped)->canExecuteCommand($this->createMock(CommandInterface::class))->granted);
    }

    /** @test */
    public function visibilityConstraintsAndUserAreTheWrappedProviders(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $constraints = VisibilityConstraints::createEmpty();
        $wrapped->expects(self::once())->method('getVisibilityConstraints')->willReturn($constraints);
        $wrapped->expects(self::once())->method('getAuthenticatedUserId')->willReturn(null);
        $this->previewTokenService->setActiveWorkspace('mcp');

        $provider = $this->provider($wrapped);
        self::assertSame($constraints, $provider->getVisibilityConstraints(WorkspaceName::fromString('mcp')));
        self::assertNull($provider->getAuthenticatedUserId());
    }
}
