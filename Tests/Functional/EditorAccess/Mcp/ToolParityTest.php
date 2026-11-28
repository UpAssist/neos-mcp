<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

/**
 * The tools of Editor access are the tools of the stdio client (neos-mcp-client): same names, descriptions and input
 * schemas, as in Tests/Fixtures/client-tools.json (generated with `npm run --silent export-tools` in the client).
 *
 * The only differences (spec §5.3):
 * - no neos_setup_workspace, neos_get_preview_url and neos_restart;
 * - entity CRUD only with editorAccess.tools.entityCrud and the privilege target UpAssist.Neos.Mcp:EntityCrud;
 * - no "workspace" property in any schema, and no "file_path" for neos_upload_asset;
 * - some descriptions get a fixed Editor-access sentence appended (below, literally);
 * - Neos 9 only: neos_sync_workspace (no client counterpart, right after neos_publish_changes), and the description
 *   of neos_publish_changes names it.
 */
class ToolParityTest extends McpTestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/client-tools.json';

    private const NOT_IN_EDITOR_ACCESS = ['neos_setup_workspace', 'neos_get_preview_url', 'neos_restart'];

    private const ENTITY_CRUD = ['neos_entity_discover', 'neos_entity_list', 'neos_entity_show', 'neos_entity_create', 'neos_entity_update', 'neos_entity_delete', 'neos_entity_action'];

    private const READS = 'Editor access: reads your own private AI workspace (live content plus the changes made there); there is no "workspace" argument.';
    private const WRITES = 'Editor access: writes to your own private AI workspace, never to the shared mcp workspace, your personal workspace or live; there is no "workspace" argument. The editor reviews the changes in the Neos backend under Management → Workspaces, at "AI – <name>" (open its review), where each change can be published or discarded; the editor should not select the AI workspace as their own target workspace (their own publishes would then go into it).';

    private const ADDITIONS = [
        'neos_get_site_context' => 'Editor access: "mcpWorkspace" and "workflowInstructions" name your own private AI workspace.',
        'neos_list_pages' => self::READS,
        'neos_get_page_content' => self::READS,
        'neos_get_document_properties' => self::READS,
        'neos_list_pending_changes' => 'Editor access: lists the changes in your own private AI workspace; there is no "workspace" argument.',
        'neos_create_content_node' => self::WRITES,
        'neos_update_node_property' => self::WRITES,
        'neos_delete_node' => self::WRITES,
        'neos_create_document_node' => self::WRITES,
        'neos_move_node' => self::WRITES,
        'neos_create_node_variant' => self::WRITES,
        'neos_publish_changes' => 'Editor access: publishes your own private AI workspace to live; there is no "workspace" argument. '
            . 'Only call this when the user explicitly asks to publish. '
            . "Drafts in the editor's personal workspace are never included. "
            . 'If the editor also changed the same node themselves, whoever publishes last wins. '
            . 'If publishing fails because the AI workspace conflicts with changes published to live in the meantime, call neos_sync_workspace.',
        'neos_upload_asset' => 'Editor access: there is no file_path (the server cannot read your files); pass a url (https only, public hosts only, no redirects, at most 20 MiB) or base64_content (at most about 3 MiB of file data: the request body is limited to about 4 MiB). The asset goes into the shared Media Manager at once, not into your AI workspace: other editors see it, and its resource URL is public, even before anything is published. Missing tags and asset collections are created for the whole site.',
    ];

    /**
     * Tools of Editor access without a counterpart in the client (JSON as tools/list gives it), after the named tool.
     */
    private const EDITOR_ACCESS_ONLY = [
        'neos_publish_changes' => '{"name":"neos_sync_workspace","description":"Rebase the AI workspace onto its base. Without force a conflict changes nothing and lists the conflicting nodes. Use force only when the user explicitly asks for it, after naming the changes that will be lost.","inputSchema":{"type":"object","properties":{"force":{"type":"boolean","description":"Discard the changes of the AI workspace that conflict with its base and rebase anyway. Only when the user explicitly asks for it, after naming the changes that will be lost (the conflicts of a call without force)."}},"additionalProperties":false,"$schema":"http://json-schema.org/draft-07/schema#"}}',
    ];

    public function setUp(): void
    {
        parent::setUp();
        $this->createUser('admin', ['Neos.Neos:Administrator', 'UpAssist.Neos.Mcp:EditorAccess']);
    }

    /**
     * @test
     */
    public function testToolsMatchClientFixture(): void
    {
        self::assertSame(self::json($this->expectedTools(includeEntityCrud: false)), self::json($this->listTools('editor')));
    }

    /**
     * @test
     */
    public function entityCrudToolsOnlyWhenEnabledAndGranted(): void
    {
        // off (the default), even for an administrator
        self::assertSame([], array_intersect(self::ENTITY_CRUD, array_column($this->listTools('admin', asArrays: true), 'name')));

        $this->setSetting('tools', ['entityCrud' => true]);
        // on, but the editor's roles do not grant UpAssist.Neos.Mcp:EntityCrud
        self::assertSame([], array_intersect(self::ENTITY_CRUD, array_column($this->listTools('editor', asArrays: true), 'name')));
        // on and granted (Neos.Neos:Administrator)
        self::assertSame(self::json($this->expectedTools(includeEntityCrud: true)), self::json($this->listTools('admin')));
    }

    /**
     * Every tool of the client is accounted for: it is in Editor access, or deliberately left out (or entity CRUD).
     * A new tool in the client (a regenerated fixture) fails here until Editor access gets it or excludes it.
     *
     * @test
     */
    public function everyClientToolIsAccountedFor(): void
    {
        $this->setSetting('tools', ['entityCrud' => true]);
        $offered = array_column($this->listTools('admin', asArrays: true), 'name');

        $fixture = $this->fixture(true);
        self::assertNotEmpty($fixture);
        foreach ($fixture as $tool) {
            self::assertIsString($tool['name']);
            self::assertIsString($tool['description']);
            self::assertSame('object', $tool['inputSchema']['type'] ?? null, $tool['name']);
            self::assertTrue(
                in_array($tool['name'], $offered, true) !== in_array($tool['name'], self::NOT_IN_EDITOR_ACCESS, true),
                $tool['name'] . ' must be either offered or deliberately left out'
            );
        }
        self::assertSame(count($fixture) - count(self::NOT_IN_EDITOR_ACCESS) + count(self::EDITOR_ACCESS_ONLY), count($offered), 'no tool beyond the client and EDITOR_ACCESS_ONLY');
        foreach (self::EDITOR_ACCESS_ONLY as $json) {
            self::assertContains(json_decode($json, false, 512, JSON_THROW_ON_ERROR)->name, $offered);
        }
        foreach (array_keys(self::ADDITIONS) as $name) {
            self::assertContains($name, $offered);
        }
    }

    /**
     * Strict comparison: key order, types, and {} versus [] all count.
     *
     * @param list<object> $tools
     */
    private static function json(array $tools): string
    {
        return json_encode($tools, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * The fixture, filtered and adapted to Editor access, as decoded JSON objects (so {} and [] stay distinct).
     *
     * @return list<object>
     */
    private function expectedTools(bool $includeEntityCrud): array
    {
        $expected = [];
        foreach ($this->fixture(false) as $tool) {
            if (in_array($tool->name, self::NOT_IN_EDITOR_ACCESS, true)) {
                continue;
            }
            if (!$includeEntityCrud && in_array($tool->name, self::ENTITY_CRUD, true)) {
                continue;
            }
            $schema = $tool->inputSchema;
            $drop = $tool->name === 'neos_upload_asset' ? ['workspace', 'file_path'] : ['workspace'];
            foreach ($drop as $property) {
                if (isset($schema->properties->{$property})) {
                    unset($schema->properties->{$property});
                }
            }
            if (isset($schema->required)) {
                $schema->required = array_values(array_diff($schema->required, $drop));
            }
            $description = $tool->description;
            if (isset(self::ADDITIONS[$tool->name])) {
                $description .= ' ' . self::ADDITIONS[$tool->name];
            }
            $expected[] = (object)['name' => $tool->name, 'description' => $description, 'inputSchema' => $schema];
            if (isset(self::EDITOR_ACCESS_ONLY[$tool->name])) {
                $expected[] = json_decode(self::EDITOR_ACCESS_ONLY[$tool->name], false, 512, JSON_THROW_ON_ERROR);
            }
        }
        return $expected;
    }

    /**
     * @return list<object>|list<array<string, mixed>>
     */
    private function fixture(bool $asArrays): array
    {
        return json_decode((string)file_get_contents(self::FIXTURE), $asArrays, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * tools/list as the given account sees it: name, description and inputSchema of each tool.
     *
     * @return list<object>|list<array<string, mixed>>
     */
    private function listTools(string $username, bool $asArrays = false): array
    {
        $jwt = $this->issueToken($username, 'at-' . $username . '-' . bin2hex(random_bytes(4)));
        $this->persistAndForget();
        $sessionId = $this->initializedSession($jwt);
        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $sessionId]);
        self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $message = json_decode((string)$response->getBody(), $asArrays, 512, JSON_THROW_ON_ERROR);
        $tools = [];
        foreach (($asArrays ? $message['result']['tools'] : $message->result->tools) as $tool) {
            $tools[] = $asArrays
                ? ['name' => $tool['name'], 'description' => $tool['description'] ?? null, 'inputSchema' => $tool['inputSchema']]
                : (object)['name' => $tool->name, 'description' => $tool->description ?? null, 'inputSchema' => $tool->inputSchema];
        }
        return $tools;
    }
}
