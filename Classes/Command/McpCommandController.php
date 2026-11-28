<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Command;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use UpAssist\Neos\Mcp\EditorAccess\Diagnostics\EditorAccessChecker;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\BoundedStreamHttpClient;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyPairGenerator;
use UpAssist\Neos\Mcp\Service\AiWorkspaceRecords;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * CLI commands for MCP content operations.
 * All commands output JSON for machine consumption (MCP/AI tools).
 */
class McpCommandController extends CommandController
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

    /**
     * @Flow\Inject
     * @var AiWorkspaceRecords
     */
    protected $aiWorkspaceRecords;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceName", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceName;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceTitle", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceTitle;

    /**
     * @Flow\InjectConfiguration(path="mcpWorkspaceDescription", package="UpAssist.Neos.Mcp")
     * @var string
     */
    protected $mcpWorkspaceDescription;

    /**
     * @Flow\Inject
     * @var KeyPairGenerator
     */
    protected $keyPairGenerator;

    /**
     * @Flow\Inject(lazy=false)
     * @var EditorAccessConfiguration
     */
    protected $editorAccessConfiguration;

    /**
     * List all sites of the instance
     */
    public function listSitesCommand(): void
    {
        $sites = $this->crService->listSites();
        $this->outputJson(['count' => count($sites), 'sites' => $sites]);
    }

    /**
     * Show site context: site info, node types, and page tree
     *
     * @param string $site Site node name; defaults to the default site
     */
    public function siteContextCommand(string $site = ''): void
    {
        $this->selectSiteOrQuit($site);
        $currentSite = $this->crService->getCurrentSite();
        $siteNode = $this->crService->getSiteNode('live');
        $nodeTypes = $this->crService->getNodeTypes('all');
        $pages = $this->crService->collectDocumentNodes($siteNode, 'live');

        $this->outputJson([
            'apiVersion' => 2,
            'siteName' => $currentSite->getName(),
            'siteNodeName' => $currentSite->getNodeName()->value,
            'siteNodeAggregateId' => $siteNode->aggregateId->value,
            'mcpWorkspace' => $this->mcpWorkspaceName,
            'nodeTypes' => $nodeTypes,
            'pages' => $pages,
        ]);
    }

    /**
     * List all document pages
     *
     * @param string $workspace Workspace name
     * @param string $site Site node name; defaults to the default site
     */
    public function listPagesCommand(string $workspace = 'mcp', string $site = ''): void
    {
        $this->selectSiteOrQuit($site);
        $siteNode = $this->crService->getSiteNode($workspace);
        $pages = $this->crService->collectDocumentNodes($siteNode, $workspace);
        $this->outputJson(['pages' => $pages]);
    }

    /**
     * Get content nodes for a specific page
     */
    public function getPageContentCommand(string $nodeAggregateId, string $workspace = 'mcp'): void
    {
        $pageNode = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($pageNode === null) {
            $this->outputJson(['error' => 'Node not found: ' . $nodeAggregateId]);
            $this->quit(1);
            return;
        }

        $subgraph = $this->crService->getSubgraph($workspace);
        $cr = $this->crService->getContentRepository();

        $contentNodes = [];
        $children = $this->crService->findChildNodes($pageNode->aggregateId, $workspace);
        foreach ($children as $child) {
            $childNodeType = $cr->getNodeTypeManager()->getNodeType($child->nodeTypeName);
            if ($childNodeType !== null && $childNodeType->isOfType('Neos.Neos:ContentCollection')) {
                foreach ($this->crService->collectContentNodes($child, $workspace) as $node) {
                    $contentNodes[] = $node;
                }
            }
        }

        $this->outputJson([
            'page' => array_merge($this->crService->serializeNode($pageNode, $subgraph), [
                'title' => $pageNode->getProperty('title') ?? $pageNode->name?->value ?? '',
                'properties' => $this->crService->serializeNodeProperties($pageNode),
            ]),
            'contentNodes' => $contentNodes,
        ]);
    }

    /**
     * Create a new content node
     */
    public function createContentNodeCommand(string $parentId, string $nodeType, string $properties = '{}', string $workspace = 'mcp'): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

        $props = json_decode($properties, true) ?? [];
        $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
        $nodeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

        $newNodeId = $this->crService->createNode($workspace, $parentId, $nodeType, $props, $nodeName);
        $newNode = $this->crService->findNodeById($newNodeId->value, $workspace);
        $subgraph = $this->crService->getSubgraph($workspace);

        $this->outputJson([
            'success' => true,
            'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
        ]);
    }

    /**
     * Create a new document node
     */
    public function createDocumentNodeCommand(string $parentId, string $nodeType, string $nodeName = '', string $properties = '{}', string $workspace = 'mcp'): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

        $props = json_decode($properties, true) ?? [];

        if ($nodeName !== '') {
            $safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '-', $nodeName));
        } else {
            $safeName = strtolower(preg_replace('/[^a-z0-9]/i', '-', $nodeType));
            $safeName = $safeName . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }

        $newNodeId = $this->crService->createNode($workspace, $parentId, $nodeType, $props, $safeName);
        $newNode = $this->crService->findNodeById($newNodeId->value, $workspace);
        $subgraph = $this->crService->getSubgraph($workspace);

        $this->outputJson([
            'success' => true,
            'node' => $newNode !== null ? $this->crService->serializeNode($newNode, $subgraph) : ['nodeAggregateId' => $newNodeId->value],
        ]);
    }

    /**
     * Update a single property on a node
     */
    public function updateNodePropertyCommand(string $nodeAggregateId, string $property, string $value, string $workspace = 'mcp'): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

        $node = $this->crService->findNodeById($nodeAggregateId, $workspace);
        if ($node === null) {
            $this->outputJson(['error' => 'Node not found: ' . $nodeAggregateId]);
            $this->quit(1);
            return;
        }

        if ($property === '_hidden') {
            $hidden = strtolower($value) === 'true' || $value === '1';
            $this->crService->setNodeHidden($workspace, $nodeAggregateId, $hidden);
        } else {
            $resolvedValue = $this->crService->resolvePropertyValue($node, $property, $value, $workspace);
            $this->crService->setNodeProperties($workspace, $nodeAggregateId, [$property => $resolvedValue]);
        }

        $this->outputJson([
            'success' => true,
            'nodeAggregateId' => $nodeAggregateId,
            'property' => $property,
            'newValue' => $value,
        ]);
    }

    /**
     * Move a node (provide exactly one of newParentId, insertBeforeId, or insertAfterId)
     */
    public function moveNodeCommand(string $nodeAggregateId, string $newParentId = '', string $insertBeforeId = '', string $insertAfterId = '', string $workspace = 'mcp'): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);

        if ($insertBeforeId !== '') {
            $this->crService->moveNode($workspace, $nodeAggregateId, newSucceedingSiblingId: $insertBeforeId);
        } elseif ($insertAfterId !== '') {
            $this->crService->moveNode($workspace, $nodeAggregateId, newPrecedingSiblingId: $insertAfterId);
        } elseif ($newParentId !== '') {
            $this->crService->moveNode($workspace, $nodeAggregateId, newParentId: $newParentId);
        } else {
            $this->outputJson(['error' => 'Provide one of: newParentId, insertBeforeId, insertAfterId']);
            $this->quit(1);
            return;
        }

        $this->outputJson(['success' => true, 'nodeAggregateId' => $nodeAggregateId]);
    }

    /**
     * Delete a node
     */
    public function deleteNodeCommand(string $nodeAggregateId, string $workspace = 'mcp'): void
    {
        $this->crService->ensureWorkspace($this->mcpWorkspaceName, $this->mcpWorkspaceTitle, $this->mcpWorkspaceDescription);
        $this->crService->removeNode($workspace, $nodeAggregateId);
        $this->outputJson(['success' => true, 'removedNodeAggregateId' => $nodeAggregateId]);
    }

    /**
     * List pending changes in a workspace
     *
     * @param string $workspace Workspace name
     * @param string $site Only list changes of this site (site node name)
     */
    public function listPendingChangesCommand(string $workspace = 'mcp', string $site = ''): void
    {
        $this->selectSiteOrQuit($site);
        if (!$this->crService->workspaceExists($workspace)) {
            $this->outputJson(['pendingChanges' => [], 'workspace' => $workspace, 'count' => 0]);
            return;
        }
        $selectedSite = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $changes = $this->crService->getPendingChanges($workspace, $selectedSite);
        $this->outputJson(['workspace' => $workspace, 'site' => $selectedSite?->getNodeName()->value, 'count' => count($changes), 'pendingChanges' => $changes]);
    }

    /**
     * Publish all pending changes from a workspace to live
     *
     * @param string $workspace Workspace name
     * @param string $site Only publish changes of this site (site node name)
     */
    public function publishChangesCommand(string $workspace = 'mcp', string $site = ''): void
    {
        $this->selectSiteOrQuit($site);
        $selectedSite = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $count = $this->crService->publishWorkspace($workspace, $selectedSite);
        $this->outputJson(['success' => true, 'publishedNodes' => $count, 'workspace' => $workspace, 'site' => $selectedSite?->getNodeName()->value, 'targetWorkspace' => 'live']);
    }

    private function selectSiteOrQuit(string $site): void
    {
        try {
            $this->crService->selectSite($site);
        } catch (\RuntimeException $e) {
            $this->outputJson(['error' => $e->getMessage()]);
            $this->quit(1);
        }
    }

    /**
     * List assets from the Media Manager
     */
    public function listAssetsCommand(string $mediaType = 'image', string $tag = '', int $limit = 50): void
    {
        // Delegate to the same logic as the HTTP controller
        // For CLI, we keep it simple and use the service directly
        $this->outputJson(['info' => 'Use the HTTP bridge for asset listing (requires AssetRepository query)']);
    }

    /**
     * Generate the OAuth keys for Editor access
     *
     * Creates an RSA key pair (private.key with mode 0600, public.key with mode 0644) and an encryption key, and prints
     * the .env lines to configure them. Existing key files are never overwritten unless --force is given (this
     * invalidates every token that was issued with the old keys).
     *
     * Without --path the files go to Data/Persistent/UpAssist.Neos.Mcp/. The private key itself is never printed.
     *
     * Release-based deploys (Deployer, releases/N): pass --path=<shared dir> (for example the shared/Data/Persistent
     * directory) or put the keys inline in .env, otherwise the next deploy removes them.
     *
     * @param string|null $path Directory to write private.key and public.key to
     * @param bool $force Replace existing key files
     * @return void
     */
    public function generateKeysCommand(?string $path = null, bool $force = false): void
    {
        $directory = $path !== null && $path !== '' ? $path : FLOW_PATH_DATA . 'Persistent/UpAssist.Neos.Mcp';
        try {
            $result = $this->keyPairGenerator->generate($directory, $force);
        } catch (\RuntimeException $exception) {
            $this->outputLine('<error>%s</error>', [$exception->getMessage()]);
            $this->quit(1);
        }

        // the resolved paths go into .env: a path through releases/N/ breaks once that release is cleaned up
        $privatePath = realpath($result['privatePath']) ?: $result['privatePath'];
        $publicPath = realpath($result['publicPath']) ?: $result['publicPath'];
        $this->outputLine('Wrote %s (mode 0600) and %s (mode 0644).', [$privatePath, $publicPath]);
        $warning = self::releaseDirectoryWarning($privatePath);
        if ($warning !== null) {
            $this->outputLine();
            $this->outputLine('<error>%s</error>', [$warning]);
        }
        $this->outputLine();
        $this->outputLine('Add these lines to the .env of the environment:');
        $this->outputLine();
        $this->outputLine('NEOS_MCP_OAUTH_PRIVATE_KEY=%s', [$privatePath]);
        $this->outputLine('NEOS_MCP_OAUTH_PUBLIC_KEY=%s', [$publicPath]);
        $this->outputLine('NEOS_MCP_OAUTH_ENCRYPTION_KEY=%s', [$this->keyPairGenerator->generateEncryptionKey()]);
        $this->outputLine();
        $this->outputLine('Keep the private key and the encryption key secret and out of version control.');
    }

    /**
     * A warning when a key file lies inside a release directory (`/releases/` in its resolved path, as Deployer and
     * similar tools lay out a deploy): the next deploys remove it, and every connection breaks. Null otherwise. A path
     * through a symlink into the shared directory (Deployer's shared Data/Persistent) is fine: only its resolved path
     * goes into .env.
     */
    public static function releaseDirectoryWarning(string $resolvedPath): ?string
    {
        if (!str_contains($resolvedPath, '/releases/')) {
            return null;
        }
        return sprintf(
            'Warning: %s is inside a release directory: a later deploy removes it and every connection breaks. Run this command again with --path=<a shared directory> (Deployer: under shared/Data/Persistent) or put the keys inline in .env.',
            $resolvedPath
        );
    }

    /**
     * Check a server for Editor access before connecting Claude
     *
     * Checks the configuration, the metadata URLs, the MCP endpoint (401 challenge, with Host = the resource URL's host),
     * whether the Authorization header reaches PHP (sent as "Bearer test", never a real token), port 443 and the table
     * of the AI workspace records (upassist_neos_mcp_aiworkspace).
     * Prints one OK/FAIL line per check. Exit code 0 when everything is OK, 1 otherwise.
     *
     * @param string|null $url Base URL to test (pass it as --url), default is the resourceUrl setting
     * @return void
     */
    public function checkEditorAccessCommand(?string $url = null): void
    {
        $report = (new EditorAccessChecker())->check(
            $this->editorAccessConfiguration,
            new BoundedStreamHttpClient(10.0),
            $url
        );
        foreach ($report['lines'] as $line) {
            $this->outputLine('%s', [$line]);
        }
        // Neos 9 only: the provenance records of the AI workspaces (without them no AI workspace is created: 503)
        $problem = $this->aiWorkspaceRecords->tableProblem();
        if ($problem !== null) {
            $this->outputLine('FAIL AI workspace records: %s; run ./flow doctrine:migrate', [$problem]);
            $this->quit(1);
        }
        $this->outputLine('OK AI workspace records: table upassist_neos_mcp_aiworkspace is present');
        if (!$report['ok']) {
            $this->quit(1);
        }
    }

    private function outputJson(array $data): void
    {
        $this->output->outputLine(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
