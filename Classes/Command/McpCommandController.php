<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Command;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use UpAssist\Neos\Mcp\EditorAccess\Diagnostics\EditorAccessChecker;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\BoundedStreamHttpClient;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\KeyPairGenerator;

/**
 * @Flow\Scope("singleton")
 */
class McpCommandController extends CommandController
{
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
     * whether the Authorization header reaches PHP (sent as "Bearer test", never a real token) and port 443.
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
        if (!$report['ok']) {
            $this->quit(1);
        }
    }
}
