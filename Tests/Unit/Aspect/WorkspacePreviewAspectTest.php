<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Aspect;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\Context;
use Neos\Flow\Aop\Advice\AdviceChain;
use Neos\Flow\Aop\JoinPointInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Aspect\WorkspacePreviewAspect;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * During a preview, an anonymous visitor may use the preview workspace, and only that one.
 */
class WorkspacePreviewAspectTest extends UnitTestCase
{
    private PreviewTokenService $previewTokenService;

    private WorkspacePreviewAspect $aspect;

    /** @var SecurityContext&\PHPUnit\Framework\MockObject\MockObject */
    private SecurityContext $securityContext;

    private bool $checksDisabledDuringProceed = false;

    protected function setUp(): void
    {
        $this->previewTokenService = new PreviewTokenService();
        $this->securityContext = $this->createMock(SecurityContext::class);
        $this->aspect = new WorkspacePreviewAspect();
        $this->set($this->aspect, 'previewTokenService', $this->previewTokenService);
        $this->set($this->aspect, 'securityContext', $this->securityContext);
    }

    /**
     * Like UnitTestCase::inject(), without ReflectionProperty::setAccessible(), which PHP 8.5 reports as deprecated.
     */
    private function set(object $object, string $property, mixed $value): void
    {
        (new \ReflectionProperty($object, $property))->setValue($object, $value);
    }

    /**
     * @return array{0: JoinPointInterface, 1: Workspace, 2: \ArrayObject}
     */
    private function joinPointFor(string $contextWorkspaceName): array
    {
        $context = $this->createMock(Context::class);
        $context->method('getWorkspaceName')->willReturn($contextWorkspaceName);
        $workspace = $this->createMock(Workspace::class);
        $arguments = new \ArrayObject();

        $adviceChain = $this->createMock(AdviceChain::class);
        $adviceChain->method('proceed')->willReturnCallback(function () use ($workspace) {
            $this->checksDisabledDuringProceed = $this->checksDisabled;
            return $workspace;
        });

        $joinPoint = $this->createMock(JoinPointInterface::class);
        $joinPoint->method('getProxy')->willReturn($context);
        $joinPoint->method('getAdviceChain')->willReturn($adviceChain);
        $joinPoint->method('setMethodArgument')->willReturnCallback(function (string $name, $value) use ($arguments): void {
            $arguments[$name] = $value;
        });

        return [$joinPoint, $workspace, $arguments];
    }

    private bool $checksDisabled = false;

    private function securityContextRunsCallbacksWithChecksDisabled(): void
    {
        $this->securityContext->expects(self::once())->method('withoutAuthorizationChecks')
            ->willReturnCallback(function (\Closure $callback): void {
                $this->checksDisabled = true;
                try {
                    $callback();
                } finally {
                    $this->checksDisabled = false;
                }
            });
    }

    /** @test */
    public function withoutPreviewTheWorkspaceIsValidatedAsUsual(): void
    {
        [$joinPoint, $workspace] = $this->joinPointFor('mcp');
        $this->securityContext->expects(self::never())->method('withoutAuthorizationChecks');

        self::assertSame($workspace, $this->aspect->allowPreviewWorkspace($joinPoint));
    }

    /** @test */
    public function duringAPreviewAnotherWorkspaceIsValidatedAsUsual(): void
    {
        $this->previewTokenService->setActiveWorkspace('mcp');
        [$joinPoint, $workspace] = $this->joinPointFor('user-admin');
        $this->securityContext->expects(self::never())->method('withoutAuthorizationChecks');

        self::assertSame($workspace, $this->aspect->allowPreviewWorkspace($joinPoint));
    }

    /** @test */
    public function duringAPreviewThePreviewWorkspacePassesWithoutBeingCreated(): void
    {
        $this->previewTokenService->setActiveWorkspace('mcp');
        [$joinPoint, $workspace, $arguments] = $this->joinPointFor('mcp');
        $this->securityContextRunsCallbacksWithChecksDisabled();

        self::assertSame($workspace, $this->aspect->allowPreviewWorkspace($joinPoint));
        self::assertTrue($this->checksDisabledDuringProceed);
        self::assertFalse($arguments['createWorkspaceIfNecessary']);
    }
}
