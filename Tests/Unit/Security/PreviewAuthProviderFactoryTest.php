<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\Security;

use Neos\ContentRepository\Core\Factory\AuthProviderFactoryInterface;
use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Feature\Security\Dto\Privilege;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepositoryRegistry\Exception\InvalidConfigurationException;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Security\PreviewAuthProvider;
use UpAssist\Neos\Mcp\Security\PreviewAuthProviderFactory;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * The factory wraps the configured auth provider factory, and refuses a configuration that cannot work.
 */
class PreviewAuthProviderFactoryTest extends UnitTestCase
{
    private function factory(?string $wrappedFactoryName, ?object $wrappedFactory = null): PreviewAuthProviderFactory
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturn($wrappedFactory);

        $factory = new PreviewAuthProviderFactory();
        $this->inject($factory, 'objectManager', $objectManager);
        $this->inject($factory, 'previewTokenService', new PreviewTokenService());
        $this->inject($factory, 'wrappedAuthProviderFactory', $wrappedFactoryName);
        return $factory;
    }

    private function build(PreviewAuthProviderFactory $factory): AuthProviderInterface
    {
        return $factory->build(ContentRepositoryId::fromString('default'), $this->createMock(ContentGraphReadModelInterface::class));
    }

    /** @test */
    public function wrapsTheAuthProviderOfTheConfiguredFactory(): void
    {
        $wrapped = $this->createMock(AuthProviderInterface::class);
        $wrapped->expects(self::once())->method('canReadNodesFromWorkspace')->willReturn(Privilege::denied('wrapped'));
        $wrappedFactory = $this->createMock(AuthProviderFactoryInterface::class);
        $wrappedFactory->expects(self::once())->method('build')->willReturn($wrapped);

        $provider = $this->build($this->factory('Some\\AuthProviderFactory', $wrappedFactory));

        self::assertInstanceOf(PreviewAuthProvider::class, $provider);
        self::assertSame('wrapped', $provider->canReadNodesFromWorkspace(WorkspaceName::fromString('live'))->getReason());
    }

    /** @test */
    public function refusesAMissingWrappedFactory(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->build($this->factory(null));
    }

    /** @test */
    public function refusesToWrapItself(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->build($this->factory(PreviewAuthProviderFactory::class, new PreviewAuthProviderFactory()));
    }

    /** @test */
    public function refusesAnObjectThatIsNoAuthProviderFactory(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->build($this->factory('Some\\Other\\Service', new \stdClass()));
    }
}
