<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Mcp\Server\Server;
use Mcp\Server\Session\FileSessionLock;
use Mcp\Server\Session\Psr16SessionStore;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cache\CacheManager;
use Neos\Flow\Package\PackageManager;
use Neos\Flow\Utility\Environment;
use Psr\Log\LoggerInterface;

/**
 * Builds the MCP server (mcp/sdk) for one request of Editor access.
 *
 * - Sessions live in the Flow cache `UpAssist_Neos_Mcp_Sessions` (PSR-16), so every PHP-FPM worker sees them.
 *   A session is bound to the principal that opened it (see McpEndpoint).
 * - Requests of one session are serialized with a file lock under Data/Temporary.
 *
 * @Flow\Scope("singleton")
 */
class McpServerFactory
{
    public const SERVER_NAME = 'UpAssist.Neos.Mcp';
    public const SESSION_PREFIX = 'mcp-';
    public const SESSION_TTL = 3600;

    public const SESSION_CACHE = 'UpAssist_Neos_Mcp_Sessions';

    /**
     * @Flow\Inject
     * @var CacheManager
     */
    protected $cacheManager;

    /**
     * @Flow\Inject
     * @var Instructions
     */
    protected $instructions;

    /**
     * @Flow\Inject
     * @var ToolRegistry
     */
    protected $toolRegistry;

    /**
     * @Flow\Inject
     * @var PackageManager
     */
    protected $packageManager;

    /**
     * @Flow\Inject
     * @var Environment
     */
    protected $environment;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger", lazy=false)
     * @var LoggerInterface
     */
    protected $logger;

    public function create(EditorContext $context): Server
    {
        $builder = Server::builder()
            ->setServerInfo(self::SERVER_NAME, $this->packageVersion())
            ->setInstructions($this->instructions->forContext($context))
            ->setSession(new Psr16SessionStore(new HashedKeySimpleCache($this->cacheManager->getSimpleCache(self::SESSION_CACHE)), self::SESSION_PREFIX, self::SESSION_TTL))
            ->setSessionLock(new FileSessionLock($this->environment->getPathToTemporaryDirectory() . 'McpSessionLocks', 30.0, $this->logger))
            ->setLogger($this->logger);
        $this->toolRegistry->registerAll($builder, $context);
        return $builder->build();
    }

    private function packageVersion(): string
    {
        $version = $this->packageManager->getPackage('UpAssist.Neos.Mcp')->getInstalledVersion();
        return is_string($version) && trim($version) !== '' ? $version : 'dev';
    }
}
