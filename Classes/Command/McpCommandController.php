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

        $this->outputLine('Wrote %s (mode 0600) and %s (mode 0644).', [$result['privatePath'], $result['publicPath']]);
        $this->outputLine();
        $this->outputLine('Add these lines to the .env of the environment:');
        $this->outputLine();
        $this->outputLine('NEOS_MCP_OAUTH_PRIVATE_KEY=%s', [$result['privatePath']]);
        $this->outputLine('NEOS_MCP_OAUTH_PUBLIC_KEY=%s', [$result['publicPath']]);
        $this->outputLine('NEOS_MCP_OAUTH_ENCRYPTION_KEY=%s', [$this->keyPairGenerator->generateEncryptionKey()]);
        $this->outputLine();
        $this->outputLine('Keep the private key and the encryption key secret and out of version control.');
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
