<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

/**
 * The MCP endpoint of Editor access over HTTP, as Claude calls it: Streamable HTTP with a Bearer access token.
 */
class McpEndpointTest extends McpTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->createUser('other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->setInterfaceLanguage('editor', 'nl');
    }

    // ---- authorization -----------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testNoTokenGives401WithResourceMetadataChallenge(): void
    {
        $response = $this->mcp(null, $this->initializeMessage());

        self::assertSame(401, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringStartsWith('Bearer ', $challenge);
        // from editorAccess.resourceUrl, never from the Host header (the request went to localhost)
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge);
        self::assertStringNotContainsString('localhost', $challenge);
        self::assertStringNotContainsString('error=', $challenge, 'no credentials: a plain challenge (RFC 6750 section 3.1)');
        self::assertFalse($response->hasHeader('Location'));
        self::assertFalse($response->hasHeader('Mcp-Session-Id'));
    }

    /**
     * @test
     */
    public function invalidOrExpiredTokenGives401InvalidTokenChallenge(): void
    {
        $expired = $this->issueToken('editor', 'at-old', '-5 minutes');
        $this->persistAndForget();

        foreach (['garbage.token.value' => 'invalid', $expired => 'expired'] as $token => $reason) {
            $response = $this->mcp($token, $this->initializeMessage());
            self::assertSame(401, $response->getStatusCode(), $reason);
            $challenge = $response->getHeaderLine('WWW-Authenticate');
            self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge, $reason);
            self::assertStringContainsString('error="invalid_token"', $challenge, $reason);
            self::assertStringContainsString('error_description="' . $reason . '"', $challenge, $reason);
        }
    }

    /**
     * @test
     */
    public function nonBearerAuthorizationGives401Challenge(): void
    {
        $response = $this->mcp(null, $this->initializeMessage(), ['Authorization' => 'Basic ' . base64_encode('editor:secret')]);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $response->getHeaderLine('WWW-Authenticate'));
    }

    /**
     * @test
     */
    public function developerTokenAndXMcpTokenAreNoEditorAccess(): void
    {
        $response = $this->mcp('functional-test-token', $this->initializeMessage());
        self::assertSame(401, $response->getStatusCode());

        $response = $this->mcp(null, $this->initializeMessage(), ['X-MCP-Token' => 'functional-test-token']);
        self::assertSame(401, $response->getStatusCode());

        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $response = $this->mcp(null, $this->initializeMessage(), ['X-MCP-Token' => $jwt]);
        self::assertSame(401, $response->getStatusCode(), 'no X-MCP-Token fallback for Editor access');
    }

    /**
     * @test
     */
    public function tokenOfAccountWithoutTheRoleGives403(): void
    {
        $jwt = $this->issueToken('plain');
        $this->persistAndForget();

        $response = $this->mcp($jwt, $this->initializeMessage());

        self::assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString('resource_metadata="' . self::METADATA_URL . '"', $challenge);
        // no access at all: the challenge asks for the basic scope only, not for every scope the server knows
        self::assertStringContainsString('scope="neos:read"', $challenge);
        self::assertStringNotContainsString('serverInfo', (string)$response->getBody());
    }

    /**
     * @test
     */
    public function roleRemovedAfterIssuingGives403(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        self::assertSame(200, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());

        $account = $this->account('editor');
        $account->setRoles([$this->objectManager->get(\Neos\Flow\Security\Policy\PolicyService::class)->getRole('Neos.Neos:Editor')]);
        $this->objectManager->get(\Neos\Flow\Security\AccountRepository::class)->update($account);
        $this->persistAndForget();

        self::assertSame(403, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());
    }

    /**
     * The policy is the outer gate (the endpoint and the SDK check again, so a mistake here would not show above).
     *
     * @test
     */
    public function handleActionIsOnlyInTheEditorAccessTarget(): void
    {
        $policyService = $this->objectManager->get(\Neos\Flow\Security\Policy\PolicyService::class);
        $matcher = static fn (string $target): string => $policyService->getPrivilegeTargetByIdentifier($target)->getMatcher();

        self::assertStringContainsString('McpServerController->handleAction()', $matcher('UpAssist.Neos.Mcp:EditorAccess'));
        self::assertStringNotContainsString('McpServerController', $matcher('UpAssist.Neos.Mcp:EditorAccessLogin'));
        self::assertStringNotContainsString('handle', $matcher('UpAssist.Neos.Mcp:EditorAccessPublic'));
        self::assertStringContainsString('McpServerController->protectedResourceMetadataAction()', $matcher('UpAssist.Neos.Mcp:EditorAccessPublic'));
    }

    // ---- protected resource metadata ---------------------------------------------------------------------------

    /**
     * @test
     */
    public function testProtectedResourceMetadataBothPaths(): void
    {
        foreach (['http://localhost/.well-known/oauth-protected-resource', 'http://localhost/.well-known/oauth-protected-resource/neos/mcp/server'] as $uri) {
            $this->resetTokens();
            $response = $this->browser->request($uri, 'GET');

            self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getBody());
            self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'), $uri);
            $metadata = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(self::RESOURCE, $metadata['resource'], $uri);
            self::assertSame(['https://neos.test'], $metadata['authorization_servers'], $uri);
            self::assertSame(['neos:read', 'neos:write', 'neos:publish'], $metadata['scopes_supported'], $uri);
            self::assertSame(['header'], $metadata['bearer_methods_supported'], $uri);
        }
    }

    /**
     * @test
     */
    public function metadataComesFromConfigurationNotFromHost(): void
    {
        $response = $this->browser->request('http://evil.example/.well-known/oauth-protected-resource/neos/mcp/server', 'GET');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::RESOURCE, json_decode((string)$response->getBody(), true)['resource']);
        self::assertStringNotContainsString('evil.example', (string)$response->getBody());
    }

    // ---- MCP -------------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function testInitializeReturnsServerInfoAndInstructions(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $response = $this->mcp($jwt, $this->initializeMessage());

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertNotSame('', $response->getHeaderLine('Mcp-Session-Id'));
        $result = $this->jsonRpcResult($response, 1);
        self::assertSame('UpAssist.Neos.Mcp', $result['serverInfo']['name']);
        self::assertNotSame('', $result['serverInfo']['version']);
        self::assertSame(
            "Dit is redacteurtoegang tot Neos voor Editor Tester (rollen: Editor, AI assistant (Editor access)). "
            . "Wijzigingen komen in de AI-workspace '" . $this->workspaceName('editor') . "'. "
            . 'De redacteur bekijkt ze in de Neos-backend onder Beheer → Werkruimten (Workspaces), bij "AI – Editor Tester" (open de beoordeling), waar elke wijziging gepubliceerd of verworpen kan worden. '
            . 'De redacteur moet de AI-workspace niet als eigen doel-workspace kiezen: eigen publicaties komen daar dan in terecht. '
            . 'Publiceer alleen als de gebruiker daar expliciet om vraagt. '
            . 'Mislukt publiceren doordat de AI-workspace botst met wijzigingen die intussen live zijn gezet, roep dan neos_sync_workspace aan: dat toont de botsende nodes. Forceer alleen als de gebruiker daar expliciet om vraagt, nadat je de wijzigingen hebt genoemd die verloren gaan.',
            $result['instructions']
        );
    }

    /**
     * @test
     */
    public function instructionsFollowTheInterfaceLanguageOfTheUser(): void
    {
        $this->setInterfaceLanguage('editor', 'en');
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        $result = $this->jsonRpcResult($this->mcp($jwt, $this->initializeMessage()), 1);

        self::assertSame(
            "This is Editor access to Neos for Editor Tester (roles: Editor, AI assistant (Editor access)). "
            . "Changes go to the AI workspace '" . $this->workspaceName('editor') . "'. "
            . 'The editor reviews them in the Neos backend under Management → Workspaces, at "AI – Editor Tester" (open its review), where each change can be published or discarded. '
            . 'The editor should not select the AI workspace as their own target workspace: their own publishes would then go into it. '
            . 'Only publish when the user explicitly asks for it. '
            . 'If publishing fails because the AI workspace conflicts with changes published to live in the meantime, call neos_sync_workspace: it lists the conflicting nodes. Force it only when the user explicitly asks for it, after naming the changes that will be lost.',
            $result['instructions']
        );
    }

    /**
     * @test
     */
    public function testToolsListNamesTheEditorAccessTools(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);

        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertSame([
            'neos_get_site_context',
            'neos_list_sites',
            'neos_list_pages',
            'neos_get_page_content',
            'neos_get_document_properties',
            'neos_list_node_types',
            'neos_list_pending_changes',
            'neos_create_content_node',
            'neos_update_node_property',
            'neos_delete_node',
            'neos_publish_changes',
            'neos_sync_workspace',
            'neos_create_document_node',
            'neos_move_node',
            'neos_create_node_variant',
            'neos_list_assets',
            'neos_list_asset_tags',
            'neos_upload_asset',
        ], array_column($this->jsonRpcResult($response, 2)['tools'], 'name'));
    }

    /**
     * @test
     */
    public function testSessionSurvivesAcrossRequests(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        self::assertArrayHasKey('tools', $this->jsonRpcResult($response, 2));

        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->jsonRpcResult($response, 3));

        $unknown = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], ['Mcp-Session-Id' => '3f1b8f4e-1b2c-4d5e-8f90-123456789abc']);
        self::assertSame(404, $unknown->getStatusCode());
    }

    /**
     * @test
     */
    public function sessionCannotBeUsedWithTheTokenOfAnotherAccount(): void
    {
        $editorJwt = $this->issueToken('editor', 'at-editor');
        $otherJwt = $this->issueToken('other', 'at-other');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($editorJwt);

        $response = $this->mcp($otherJwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);

        self::assertSame(404, $response->getStatusCode(), (string)$response->getBody());
        self::assertStringNotContainsString('"tools"', (string)$response->getBody());

        $response = $this->mcp($otherJwt, null, ['Mcp-Session-Id' => $sessionId], 'DELETE');
        self::assertSame(404, $response->getStatusCode(), 'another account cannot end the session either');

        // the session itself is untouched for its own account
        $response = $this->mcp($editorJwt, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * @test
     */
    public function deleteEndsTheSession(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);

        self::assertSame(200, $this->mcp($jwt, null, ['Mcp-Session-Id' => $sessionId], 'DELETE')->getStatusCode());
        self::assertSame(404, $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId])->getStatusCode());
    }

    /**
     * @test
     */
    public function getWithoutTokenGets401AndWithTokenIsAnswered(): void
    {
        self::assertSame(401, $this->mcp(null, null, [], 'GET')->getStatusCode());

        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        // no standalone SSE stream: 405, as the SDK answers it
        self::assertSame(405, $this->mcp($jwt, null, [], 'GET')->getStatusCode());
    }

    // ---- hardening -------------------------------------------------------------------------------------------

    /**
     * MCP Streamable HTTP: servers MUST validate the Origin header. A request without Origin (Claude calls us
     * server to server) passes; a browser page of another origin gets 403.
     *
     * @test
     */
    public function originHeaderIsValidated(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        self::assertSame(200, $this->mcp($jwt, $this->initializeMessage())->getStatusCode(), 'no Origin');
        foreach (['https://claude.ai', 'https://neos.test'] as $origin) {
            $response = $this->mcp($jwt, $this->initializeMessage(), ['Origin' => $origin]);
            self::assertSame(200, $response->getStatusCode(), $origin . ': ' . $response->getBody());
        }
        foreach (['https://evil.example', 'https://claude.ai.evil.example', 'http://claude.ai', 'null'] as $origin) {
            $response = $this->mcp($jwt, $this->initializeMessage(), ['Origin' => $origin]);
            self::assertSame(403, $response->getStatusCode(), $origin . ': ' . $response->getBody());
            self::assertStringNotContainsString('serverInfo', (string)$response->getBody(), $origin);
        }
    }

    /**
     * The Host must be that of editorAccess.resourceUrl (port and case do not matter), so the SDK's same-origin rule
     * cannot allow the origin of some other host name pointing at this server.
     *
     * @test
     */
    public function hostHeaderMustBeTheResourceHost(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        foreach (['NEOS.test', 'neos.test:443'] as $host) {
            self::assertSame(200, $this->mcp($jwt, $this->initializeMessage(), ['Host' => $host])->getStatusCode(), $host);
        }
        foreach (['evil.example', 'localhost'] as $host) {
            $response = $this->mcp($jwt, $this->initializeMessage(), ['Host' => $host]);
            self::assertSame(403, $response->getStatusCode(), $host . ': ' . $response->getBody());
            // not even with an Origin equal to that host (the same-origin shortcut)
            $response = $this->mcp($jwt, $this->initializeMessage(), ['Host' => $host, 'Origin' => 'http://' . $host]);
            self::assertSame(403, $response->getStatusCode(), $host . ' same-origin');
        }
    }

    /**
     * RFC 7235: the authentication scheme is case-insensitive. Flow's BearerToken only knows "Bearer ".
     *
     * @test
     */
    public function bearerSchemeIsCaseInsensitive(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();

        foreach (['bearer', 'BEARER', 'Bearer'] as $scheme) {
            $response = $this->mcp($jwt, $this->initializeMessage(), [], 'POST', $scheme);
            self::assertSame(200, $response->getStatusCode(), $scheme . ': ' . $response->getBody());
            self::assertSame('UpAssist.Neos.Mcp', $this->jsonRpcResult($response, 1)['serverInfo']['name'], $scheme);
        }
    }

    // ---- availability ------------------------------------------------------------------------------------------

    /**
     * @test
     */
    public function disabledGives404EvenWithAValidToken(): void
    {
        $jwt = $this->issueToken('editor');
        $this->persistAndForget();
        $this->setSetting('enabled', false);

        self::assertSame(404, $this->mcp($jwt, $this->initializeMessage())->getStatusCode());
        self::assertSame(404, $this->mcp(null, $this->initializeMessage())->getStatusCode());
        self::assertSame(404, $this->browser->request('http://localhost/.well-known/oauth-protected-resource', 'GET')->getStatusCode());
    }

    /**
     * @test
     */
    public function misconfiguredGives503Json(): void
    {
        $this->setSetting('resourceUrl', 'http://neos.test/neos/mcp/server');

        foreach ([$this->mcp(null, $this->initializeMessage()), $this->browser->request('http://localhost/.well-known/oauth-protected-resource', 'GET')] as $response) {
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['error' => 'editor_access_misconfigured', 'missing' => ['resourceUrl']], json_decode((string)$response->getBody(), true));
        }
    }
}
