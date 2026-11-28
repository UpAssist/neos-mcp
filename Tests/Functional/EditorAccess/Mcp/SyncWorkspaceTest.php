<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Command\SetNodeProperties;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\NodeRemoval\Command\RemoveNodeAggregate;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;

/**
 * neos_sync_workspace (Neos 9 only): rebases the editor's AI workspace onto live. Without force a conflict changes
 * nothing (the workspace keeps its content stream and its changes; Neos 9.2 writes no event, Neos 9.0/9.1 only close
 * and reopen that content stream, see assertNothingWrittenSince()) and lists the conflicting nodes; with force
 * the conflicting changes are discarded and reported. Publishing a workspace that conflicts with live is a tool error
 * that points to neos_sync_workspace.
 */
class SyncWorkspaceTest extends McpTestCase
{
    private const ALL_SCOPES = ['neos:read', 'neos:write', 'neos:publish'];

    private const REMOVED_REASON = 'The node (or the node it belongs to) no longer exists in live: it was removed in the meantime.';

    private const PARENT_ID = 'mcp-test-sync-parent';
    private const CHILD_ID = 'mcp-test-sync-child';

    public function setUp(): void
    {
        parent::setUp();
        $this->createSites(['editor']);
    }

    /**
     * @test
     */
    public function testUpToDate(): void
    {
        [$jwt, $session] = $this->session();

        self::assertSame(
            ['status' => 'up-to-date', 'conflicts' => [], 'discarded' => []],
            $this->callToolForData($jwt, $session, 'neos_sync_workspace')
        );
        // also with force: nothing to rebase, nothing lost
        $events = $this->eventCount();
        self::assertSame(
            ['status' => 'up-to-date', 'conflicts' => [], 'discarded' => []],
            $this->callToolForData($jwt, $session, 'neos_sync_workspace', ['force' => true])
        );
        self::assertSame($events, $this->eventCount());
    }

    /**
     * @test
     */
    public function testRebaseWithoutConflicts(): void
    {
        [$jwt, $session] = $this->session();
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => self::ABOUT_ID, 'property' => 'title', 'value' => 'From AI']);
        $this->setTitleInLive(self::CONTACT_ID, 'Contact (published by someone else)');
        self::assertSame(WorkspaceStatus::OUTDATED, $this->aiWorkspaceStatus());
        self::assertSame('Contact', $this->titleIn($this->workspaceName('editor'), self::CONTACT_ID));

        self::assertSame(
            ['status' => 'rebased', 'conflicts' => [], 'discarded' => []],
            $this->callToolForData($jwt, $session, 'neos_sync_workspace')
        );

        self::assertSame(WorkspaceStatus::UP_TO_DATE, $this->aiWorkspaceStatus());
        self::assertSame('Contact (published by someone else)', $this->titleIn($this->workspaceName('editor'), self::CONTACT_ID));
        self::assertSame('From AI', $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID));
        self::assertSame(1, $this->pendingIn($this->workspaceName('editor')));
        self::assertSame('About', $this->titleIn('live', self::ABOUT_ID), 'syncing publishes nothing');
    }

    /**
     * @test
     */
    public function testConflictWithoutForceChangesNothingAndListsNodes(): void
    {
        [$jwt, $session] = $this->session();
        $this->createConflict($jwt, $session);
        $sequence = $this->lastSequenceNumber();
        $contentStream = $this->workspace()->currentContentStreamId;

        $result = $this->callToolForData($jwt, $session, 'neos_sync_workspace');

        self::assertSame('conflicts', $result['status']);
        self::assertSame([], $result['discarded']);
        self::assertSame([self::ABOUT_ID], array_column($result['conflicts'], 'nodeAggregateId'));
        self::assertSame(['nodeAggregateId', 'label', 'reason'], array_keys($result['conflicts'][0]));
        self::assertSame('From AI', $result['conflicts'][0]['label']);
        self::assertSame(self::REMOVED_REASON, $result['conflicts'][0]['reason']);

        $this->assertNothingWrittenSince($sequence);
        self::assertTrue($contentStream->equals($this->workspace()->currentContentStreamId), 'same content stream');
        self::assertSame(WorkspaceStatus::OUTDATED, $this->aiWorkspaceStatus());
        self::assertSame('From AI', $this->titleIn($this->workspaceName('editor'), self::ABOUT_ID));
        self::assertSame('Contact by AI', $this->titleIn($this->workspaceName('editor'), self::CONTACT_ID));
        self::assertSame(2, $this->pendingIn($this->workspaceName('editor')));
    }

    /**
     * @test
     */
    public function testForceDiscardsAndReportsLostChanges(): void
    {
        [$jwt, $session] = $this->session();
        $this->createConflict($jwt, $session);

        $result = $this->callToolForData($jwt, $session, 'neos_sync_workspace', ['force' => true]);

        self::assertSame('rebased', $result['status']);
        self::assertSame([], $result['conflicts']);
        self::assertSame([self::ABOUT_ID], array_column($result['discarded'], 'nodeAggregateId'));
        self::assertSame('From AI', $result['discarded'][0]['label']);
        self::assertSame(self::REMOVED_REASON, $result['discarded'][0]['reason']);

        self::assertSame(WorkspaceStatus::UP_TO_DATE, $this->aiWorkspaceStatus());
        self::assertNull($this->titleIn($this->workspaceName('editor'), self::ABOUT_ID), 'removed in live, the change to it is gone');
        self::assertSame('Contact by AI', $this->titleIn($this->workspaceName('editor'), self::CONTACT_ID), 'the change without a conflict is kept');
        self::assertSame(1, $this->pendingIn($this->workspaceName('editor')));
        self::assertSame(
            ['status' => 'up-to-date', 'conflicts' => [], 'discarded' => []],
            $this->callToolForData($jwt, $session, 'neos_sync_workspace')
        );
    }

    /**
     * Neos 9 rebases an outdated workspace while publishing; only a conflict makes it fail. That failure is a tool
     * error (409) that names neos_sync_workspace, with and without a site, and nothing goes live.
     *
     * @test
     */
    public function testPublishOutdatedSuggestsSync(): void
    {
        [$jwt, $session] = $this->session();
        $this->createConflict($jwt, $session);
        $sequence = $this->lastSequenceNumber();

        foreach ([[], ['site' => 'test-site']] as $arguments) {
            $error = self::errorText($this->callTool($jwt, $session, 'neos_publish_changes', $arguments));
            self::assertStringContainsString('neos_sync_workspace', $error, json_encode($arguments));
            self::assertStringContainsString('Nothing was published', $error);
            self::assertStringContainsString(self::ABOUT_ID, $error);
            self::assertStringContainsString('tell the user what would be lost, and only force on their explicit request', $error);
        }
        $this->assertNothingWrittenSince($sequence);
        self::assertSame('Contact', $this->titleIn('live', self::CONTACT_ID));
        self::assertSame(2, $this->pendingIn($this->workspaceName('editor')));

        // after syncing with force the rest can be published
        $this->callToolForData($jwt, $session, 'neos_sync_workspace', ['force' => true]);
        self::assertSame(1, $this->callToolForData($jwt, $session, 'neos_publish_changes')['publishedNodes']);
        self::assertSame('Contact by AI', $this->titleIn('live', self::CONTACT_ID));
    }

    /**
     * Neos' PartialWorkspaceRebaseFailed (an up-to-date workspace whose filtered publish depends on other pending
     * changes) has its own 409 without the sync pointer: synchronising cannot help. Here a new page was created below
     * another new page of test-site and then moved to second-site: publishing only second-site needs the parent.
     *
     * @test
     */
    public function testFilteredPublishOfDependentChangesHasItsOwnError(): void
    {
        [$jwt, $session] = $this->session();
        $workspace = $this->workspaceName('editor');
        self::assertSame(['status' => 'up-to-date', 'conflicts' => [], 'discarded' => []], $this->callToolForData($jwt, $session, 'neos_sync_workspace'));
        $this->withoutChecks(function () use ($workspace): void {
            $origin = OriginDimensionSpacePoint::fromArray(self::SECOND_SITE_DIMENSIONS);
            $name = WorkspaceName::fromString($workspace);
            foreach ([self::PARENT_ID => self::SITE_ID, self::CHILD_ID => self::PARENT_ID] as $id => $parentId) {
                $this->contentRepository()->handle(CreateNodeAggregateWithNode::create(
                    $name,
                    NodeAggregateId::fromString($id),
                    NodeTypeName::fromString(self::PAGE_TYPE),
                    $origin,
                    NodeAggregateId::fromString($parentId),
                    null,
                    PropertyValuesToWrite::fromArray(['title' => $id, 'uriPathSegment' => $id])
                ));
            }
            $this->contentRepository()->handle(MoveNodeAggregate::create(
                $name,
                $origin->toDimensionSpacePoint(),
                NodeAggregateId::fromString(self::CHILD_ID),
                RelationDistributionStrategy::STRATEGY_GATHER_ALL,
                NodeAggregateId::fromString(self::SECOND_SITE_ID)
            ));
        });
        self::assertSame(WorkspaceStatus::UP_TO_DATE, $this->aiWorkspaceStatus());
        $sequence = $this->lastSequenceNumber();

        $error = self::errorText($this->callTool($jwt, $session, 'neos_publish_changes', ['site' => 'second-site']));

        self::assertStringContainsString('depend on other pending changes in the AI workspace', $error);
        self::assertStringContainsString('Publish without the site/dimensions filter, or publish the related changes together.', $error);
        self::assertStringContainsString(self::CHILD_ID, $error);
        self::assertStringNotContainsString('neos_sync_workspace', $error);
        $this->assertNothingWrittenSince($sequence);
        self::assertNull($this->titleIn('live', self::CHILD_ID, self::SECOND_SITE_DIMENSIONS));

        // without the filter both go live together (each with its tethered "main" collection)
        self::assertSame(4, $this->callToolForData($jwt, $session, 'neos_publish_changes')['publishedNodes']);
        self::assertSame(self::CHILD_ID, $this->titleIn('live', self::CHILD_ID, self::SECOND_SITE_DIMENSIONS));
    }

    /**
     * @test
     */
    public function testSyncRequiresWriteScope(): void
    {
        [$jwt, $session] = $this->session(['neos:read']);

        $response = $this->mcp($jwt, [
            'jsonrpc' => '2.0',
            'id' => 30,
            'method' => 'tools/call',
            'params' => ['name' => 'neos_sync_workspace', 'arguments' => new \stdClass()],
        ], ['Mcp-Session-Id' => $session]);

        self::assertSame(403, $response->getStatusCode(), (string)$response->getBody());
        $challenge = $response->getHeaderLine('WWW-Authenticate');
        self::assertStringContainsString('error="insufficient_scope"', $challenge);
        self::assertStringContainsString('neos:write', $challenge);
    }

    /**
     * @test
     */
    public function syncToolIsOfferedWithItsDescriptionAndSchema(): void
    {
        [$jwt, $session] = $this->session();
        $response = $this->mcp($jwt, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Mcp-Session-Id' => $session]);
        $tools = array_column(json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR)['result']['tools'], null, 'name');

        self::assertArrayHasKey('neos_sync_workspace', $tools);
        self::assertSame(
            'Rebase the AI workspace onto its base. Without force a conflict changes nothing and lists the conflicting nodes. Use force only when the user explicitly asks for it, after naming the changes that will be lost.',
            $tools['neos_sync_workspace']['description']
        );
        self::assertSame(['force'], array_keys($tools['neos_sync_workspace']['inputSchema']['properties']));
        self::assertSame('boolean', $tools['neos_sync_workspace']['inputSchema']['properties']['force']['type']);
        self::assertArrayNotHasKey('required', $tools['neos_sync_workspace']['inputSchema']);
        self::assertStringContainsString('neos_sync_workspace', $tools['neos_publish_changes']['description']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * The AI workspace changes About and Contact; then someone else removes About from live: rebasing the change to
     * About conflicts, the change to Contact does not.
     */
    private function createConflict(string $jwt, string $session): void
    {
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => self::ABOUT_ID, 'property' => 'title', 'value' => 'From AI']);
        $this->callToolForData($jwt, $session, 'neos_update_node_property', ['node_id' => self::CONTACT_ID, 'property' => 'title', 'value' => 'Contact by AI']);
        $this->withoutChecks(function (): void {
            $this->contentRepository()->handle(RemoveNodeAggregate::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString(self::ABOUT_ID),
                DimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS),
                NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS
            ));
        });
        self::assertSame(WorkspaceStatus::OUTDATED, $this->aiWorkspaceStatus());
    }

    private function setTitleInLive(string $nodeAggregateId, string $title): void
    {
        $this->withoutChecks(function () use ($nodeAggregateId, $title): void {
            $this->contentRepository()->handle(SetNodeProperties::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString($nodeAggregateId),
                OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS),
                PropertyValuesToWrite::fromArray(['title' => $title])
            ));
        });
    }

    private function workspace(): \Neos\ContentRepository\Core\SharedModel\Workspace\Workspace
    {
        $workspace = $this->withoutChecks(fn () => $this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($this->workspaceName('editor'))));
        self::assertNotNull($workspace);
        return $workspace;
    }

    private function aiWorkspaceStatus(): WorkspaceStatus
    {
        return $this->workspace()->status;
    }

    /**
     * @param list<string> $scopes
     * @return array{string, string}
     */
    private function session(array $scopes = self::ALL_SCOPES): array
    {
        $jwt = $this->issueToken('editor', 'at-' . bin2hex(random_bytes(4)), '+1 hour', $scopes);
        $this->persistAndForget();
        return [$jwt, $this->initializedSession($jwt)];
    }

    private function lastSequenceNumber(): int
    {
        return (int)$this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COALESCE(MAX(sequencenumber), 0) FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events');
    }

    private function eventCount(): int
    {
        return (int)$this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events');
    }

    /**
     * Nothing changed since $sequence: Neos 9.2 writes no event at all for a failed rebase or publish; Neos 9.0/9.1
     * close the content stream of the AI workspace before simulating and reopen it afterwards. Any other event, or
     * one for another stream, fails.
     */
    private function assertNothingWrittenSince(int $sequence): void
    {
        $events = $this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative(
            'SELECT stream, type FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events WHERE sequencenumber > ? ORDER BY sequencenumber',
            [$sequence]
        );
        $stream = 'ContentStream:' . $this->workspace()->currentContentStreamId->value;
        foreach ($events as $event) {
            self::assertSame($stream, $event['stream'], 'only the content stream of the AI workspace: ' . json_encode($events));
            self::assertContains($event['type'], ['ContentStreamWasClosed', 'ContentStreamWasReopened'], json_encode($events));
        }
        self::assertContains(count($events), [0, 2], json_encode($events));
    }
}
