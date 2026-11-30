<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Security;

use Neos\ContentRepository\Core\Feature\Security\AuthProviderInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphReadModelInterface;
use Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId;
use Neos\ContentRepositoryRegistry\Exception\InvalidConfigurationException;
use Neos\ContentRepository\Core\Factory\AuthProviderFactoryInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use UpAssist\Neos\Mcp\Service\PreviewTokenService;

/**
 * Configured as the auth provider factory of the "default" content repository preset. Builds the auth provider of
 * the factory set in UpAssist.Neos.Mcp.preview.wrappedAuthProviderFactory (Neos' own by default) and wraps it in a
 * {@see PreviewAuthProvider}.
 *
 * @Flow\Scope("singleton")
 */
class PreviewAuthProviderFactory implements AuthProviderFactoryInterface
{
    /**
     * @Flow\Inject
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * Not lazy: the auth provider takes the real service, and Flow 9.0/9.1 would hand it a dependency proxy.
     *
     * @Flow\Inject(lazy=false)
     * @var PreviewTokenService
     */
    protected $previewTokenService;

    /**
     * @Flow\InjectConfiguration(path="preview.wrappedAuthProviderFactory", package="UpAssist.Neos.Mcp")
     * @var string|null
     */
    protected $wrappedAuthProviderFactory;

    public function build(ContentRepositoryId $contentRepositoryId, ContentGraphReadModelInterface $contentGraphReadModel): AuthProviderInterface
    {
        $factoryObjectName = (string)$this->wrappedAuthProviderFactory;
        if ($factoryObjectName === '' || is_a($factoryObjectName, self::class, true)) {
            throw InvalidConfigurationException::fromMessage(
                'UpAssist.Neos.Mcp.preview.wrappedAuthProviderFactory must name the auth provider factory to wrap (content repository "%s"), got "%s".',
                $contentRepositoryId->value,
                $factoryObjectName
            );
        }
        $factory = $this->objectManager->get($factoryObjectName);
        if (!$factory instanceof AuthProviderFactoryInterface) {
            throw InvalidConfigurationException::fromMessage(
                'UpAssist.Neos.Mcp.preview.wrappedAuthProviderFactory for content repository "%s" is not an instance of %s but %s.',
                $contentRepositoryId->value,
                AuthProviderFactoryInterface::class,
                get_debug_type($factory)
            );
        }

        return new PreviewAuthProvider($factory->build($contentRepositoryId, $contentGraphReadModel), $this->previewTokenService);
    }
}
