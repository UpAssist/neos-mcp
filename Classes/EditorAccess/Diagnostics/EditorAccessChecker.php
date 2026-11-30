<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Diagnostics;

use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;

/**
 * The checks behind `./flow mcp:checkEditorAccess`. Pure logic on top of a PSR-18 client, so it is tested with a stub.
 * Returns report lines: `OK`, `FAIL` or `INFO` followed by the text; the report is green when no line is FAIL.
 */
final class EditorAccessChecker
{
    public const NGINX_HINT = 'fastcgi_param HTTP_AUTHORIZATION $http_authorization;';
    public const APACHE_HINT = 'CGIPassAuth On';

    /** claude.ai and Claude Desktop call the MCP server with this user agent */
    public const CLAUDE_USER_AGENT = 'Claude-User';

    /** and fetch the OAuth metadata and tokens with an HTTP client that sends this one */
    public const OAUTH_USER_AGENT = 'python-httpx/0.28.1';

    /**
     * @return array{ok: bool, lines: list<string>}
     */
    public function check(EditorAccessConfiguration $configuration, ClientInterface $client, ?string $url = null): array
    {
        $lines = [];
        $ok = true;
        $add = static function (string $status, string $text) use (&$lines, &$ok): void {
            $lines[] = $status . ' ' . $text;
            if ($status === 'FAIL') {
                $ok = false;
            }
        };

        // 1. configuration
        $configurationOk = false;
        if (!$configuration->isEnabled()) {
            $add('FAIL', 'Configuration: editor access is disabled (UpAssist.Neos.Mcp.editorAccess.enabled is not true)');
        } else {
            if ($configuration->resourceUrl() !== '' && !$configuration->hasValidResourceUrl()) {
                $add('FAIL', sprintf(
                    'resourceUrl: must be https://<host>%s (port 443, no user info, query or fragment), not %s',
                    EditorAccessConfiguration::RESOURCE_PATH,
                    $configuration->resourceUrl()
                ));
            }
            try {
                $configuration->assertReady();
                $configurationOk = true;
                $add('OK', 'Configuration: complete, and the keys are usable (resourceUrl, oauth.privateKey, oauth.publicKey, oauth.encryptionKey)');
            } catch (EditorAccessMisconfigured $exception) {
                $reasons = $exception->getReasons();
                $add('FAIL', 'Configuration: missing or invalid: ' . implode(', ', $exception->getMissingKeys()));
                foreach ($exception->getMissingKeys() as $key) {
                    if (isset($reasons[$key])) {
                        $add('FAIL', sprintf('  %s: %s', $key, $reasons[$key]));
                    }
                }
            }
            foreach (['oauth.privateKey' => $configuration->privateKey(), 'oauth.publicKey' => $configuration->publicKey()] as $key => $setting) {
                if ($setting !== '' && !str_starts_with($setting, '-----BEGIN') && str_contains($setting, '/releases/')) {
                    $add('FAIL', sprintf(
                        '%s: the key file is inside a release directory (%s); the next deploy removes it and every connection breaks. Use a shared directory (Deployer: shared/Data/...) or inline PEM.',
                        $key,
                        $setting
                    ));
                }
            }
        }

        // 2. port 443
        $target = $url !== null && trim($url) !== '' ? trim($url) : $configuration->resourceUrl();
        $parts = parse_url($target);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
        $port = is_array($parts) ? ($parts['port'] ?? ($scheme === 'https' ? 443 : null)) : null;
        $resourceParts = parse_url($configuration->resourceUrl());
        $resourcePort = is_array($resourceParts) && isset($resourceParts['scheme'], $resourceParts['host'])
            ? ($resourceParts['port'] ?? ($resourceParts['scheme'] === 'https' ? 443 : 80))
            : null;
        if ($scheme === 'https' && $host !== '' && $port === 443 && ($resourcePort === null || $resourcePort === 443)) {
            $add('OK', 'Port: https on port 443');
        } else {
            $add('FAIL', sprintf(
                'Port: Claude only connects over https on port 443 (checked %s, resourceUrl port %s)',
                $target === '' ? '(no url)' : $target,
                $resourcePort === null ? 'unknown' : (string)$resourcePort
            ));
        }

        if (!$configurationOk || $host === '') {
            $add('INFO', 'Skipped the request checks: fix the configuration first.');
        } else {
            $base = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $resourceHost = (string)($resourceParts['host'] ?? $host);
            $this->requestChecks($client, $base, $resourceHost, $add);
        }

        $add('INFO', 'Claude calls from the Anthropic egress IP ranges 160.79.104.0/21 and 153.61.208.0/20: allow them in the firewall and the CDN (Cloudflare and the like). A block on these ranges cannot be seen from this server.');
        $add('INFO', 'Limit request bodies for /neos/mcp/server in the web server to about 4 MiB (client_max_body_size 4m in nginx, LimitRequestBody 4194304 in Apache).');

        return ['ok' => $ok, 'lines' => $lines];
    }

    /**
     * @param callable(string, string): void $add
     */
    private function requestChecks(ClientInterface $client, string $base, string $resourceHost, callable $add): void
    {
        // 3. metadata
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/neos/mcp/server'] as $path) {
            $response = $this->get($client, $base . $path, $resourceHost, [], $error);
            if ($response === null) {
                $add('FAIL', sprintf('Metadata %s: %s', $path, $error));
            } elseif ($response->getStatusCode() === 200) {
                $add('OK', sprintf('Metadata %s: 200', $path));
            } else {
                $add('FAIL', sprintf('Metadata %s: HTTP %d (expected 200)', $path, $response->getStatusCode()));
            }
        }

        // 4. MCP endpoint with Host = the resource URL's host: routing and entry point
        $response = $this->get($client, $base . '/neos/mcp/server', $resourceHost, [], $error);
        if ($response === null) {
            $add('FAIL', 'MCP server /neos/mcp/server: ' . $error);
        } elseif ($response->getStatusCode() === 401 && str_contains($response->getHeaderLine('WWW-Authenticate'), 'resource_metadata')) {
            $add('OK', 'MCP server /neos/mcp/server: 401 with the resource_metadata challenge (routing and entry point work)');
            $this->userAgentChecks($client, $base, $resourceHost, $add);
        } else {
            $add('FAIL', sprintf(
                'MCP server /neos/mcp/server: HTTP %d without a resource_metadata challenge (expected 401 with WWW-Authenticate: Bearer resource_metadata=...)',
                $response->getStatusCode()
            ));
        }

        // 5. Authorization header reaches PHP (never a real token)
        $response = $this->get($client, $base . '/neos/mcp/diagnostics/echo-auth', $resourceHost, ['Authorization' => 'Bearer test'], $error);
        if ($response === null) {
            $add('FAIL', 'Authorization header: ' . $error);
            return;
        }
        if ($response->getStatusCode() !== 200) {
            $add('FAIL', sprintf('Authorization header: echo-auth answered HTTP %d (expected 200)', $response->getStatusCode()));
            return;
        }
        $data = json_decode((string)$response->getBody(), true);
        if (is_array($data) && ($data['authorizationHeaderReceived'] ?? null) === true) {
            $add('OK', 'Authorization header: reaches PHP');
            return;
        }
        $add('FAIL', 'Authorization header: the web server does not pass it on to PHP, so Claude can never sign in. Add:');
        $add('INFO', '  nginx:  ' . self::NGINX_HINT);
        $add('INFO', '  Apache: ' . self::APACHE_HINT);
    }

    /**
     * A CDN or firewall in front of Neos (Cloudflare's bot protection, for one) may block the user agents Claude uses,
     * while the plain requests above pass. Such a block never reaches Neos: no WWW-Authenticate challenge.
     *
     * @param callable(string, string): void $add
     */
    private function userAgentChecks(ClientInterface $client, string $base, string $resourceHost, callable $add): void
    {
        $failures = [];
        $response = $this->get($client, $base . '/neos/mcp/server', $resourceHost, ['User-Agent' => self::CLAUDE_USER_AGENT], $error);
        if ($response === null) {
            $failures[] = sprintf('/neos/mcp/server with User-Agent "%s": %s', self::CLAUDE_USER_AGENT, $error);
        } elseif ($response->getStatusCode() !== 401 || !str_contains($response->getHeaderLine('WWW-Authenticate'), 'resource_metadata')) {
            $failures[] = sprintf(
                '/neos/mcp/server answered HTTP %d without a WWW-Authenticate challenge to User-Agent "%s"',
                $response->getStatusCode(),
                self::CLAUDE_USER_AGENT
            );
        }
        $response = $this->get($client, $base . '/.well-known/oauth-authorization-server', $resourceHost, ['User-Agent' => self::OAUTH_USER_AGENT], $error);
        if ($response === null) {
            $failures[] = sprintf('/.well-known/oauth-authorization-server with User-Agent "%s": %s', self::OAUTH_USER_AGENT, $error);
        } elseif ($response->getStatusCode() !== 200) {
            $failures[] = sprintf(
                '/.well-known/oauth-authorization-server answered HTTP %d to User-Agent "%s" (expected 200)',
                $response->getStatusCode(),
                self::OAUTH_USER_AGENT
            );
        }

        if ($failures === []) {
            $add('OK', 'Claude user agents: requests as Claude-User and python-httpx reach Neos');
            return;
        }
        foreach ($failures as $failure) {
            $add('FAIL', 'Claude user agents: ' . $failure);
        }
        $add('INFO', '  The request is blocked before Neos, by a CDN or firewall (Cloudflare: Bot Fight Mode, WAF or security rules).');
        $add('INFO', '  Allow the user agents Claude-User and python-httpx and the IP ranges 160.79.104.0/21 and 153.61.208.0/20.');
    }

    /**
     * @param array<string, string> $headers
     */
    private function get(ClientInterface $client, string $url, string $host, array $headers, ?string &$error): ?ResponseInterface
    {
        $error = null;
        try {
            $request = (new Request('GET', $url, ['Accept' => 'application/json']))->withHeader('Host', $host);
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            return $client->sendRequest($request);
        } catch (ClientExceptionInterface | \RuntimeException $exception) {
            $error = 'request failed: ' . $exception->getMessage();
            return null;
        }
    }
}
