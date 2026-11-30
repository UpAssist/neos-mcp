<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\ContentRepository\Core\Feature\WorkspaceCommandSkipped;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Command\RebaseWorkspace;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\ConflictingEvent;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\ConflictingEvents;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Dto\RebaseErrorHandlingStrategy;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Exception\PartialWorkspaceRebaseFailed;
use Neos\ContentRepository\Core\Feature\WorkspaceRebase\Exception\WorkspaceRebaseFailed;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceStatus;
use Neos\ContentRepository\Core\SharedModel\Exception\DimensionSpacePointIsNotYetOccupied;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateCurrentlyDoesNotExist;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateCurrentlyExists;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateDoesCurrentlyNotCoverDimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateDoesCurrentlyNotCoverDimensionSpacePointSet;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateDoesCurrentlyNotOccupyDimensionSpacePoint;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateIsDescendant;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateIsNoChild;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeAggregateIsNoSibling;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeConstraintException;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeNameIsAlreadyCovered;
use Neos\ContentRepository\Core\SharedModel\Exception\NodeTypeNotFound;
use Neos\ContentRepository\Core\SharedModel\Exception\PropertyCannotBeSet;
use Neos\ContentRepository\Core\SharedModel\Exception\ReferenceCannotBeSet;
use Neos\ContentRepository\Core\SharedModel\Exception\TetheredNodeAggregateCannotBeRemoved;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\ContentRepositoryService;

/**
 * Publishes the changes of a workspace to its base workspace. Used by the REST bridge ("Developer access") and by the
 * MCP tools ("Editor access"). Only the given workspace is published; site and dimensions are explicit arguments too,
 * and every call selects them itself, so that nothing depends on an earlier call.
 *
 * The commands go to the content repository of the site with the security context of the current request: the
 * workspace privileges of Neos apply (write on the workspace and on its base).
 *
 * @Flow\Scope("singleton")
 */
class PublishService
{
    /**
     * @Flow\Inject
     * @var ContentRepositoryService
     */
    protected $crService;

    /**
     * @Flow\Inject
     * @var NodeLocator
     */
    protected $nodeLocator;

    /**
     * @Flow\Inject
     * @var EditorAccessGuard
     */
    protected $guard;

    /**
     * @Flow\Inject
     * @var NodeLabelGeneratorInterface
     */
    protected $nodeLabelGenerator;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger")
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Short conflict reasons per exception of the content repository (classes of Neos 9.0–9.2).
     */
    private const CONFLICT_REASONS = [
        NodeAggregateCurrentlyDoesNotExist::class => 'The node (or the node it belongs to) no longer exists in live: it was removed in the meantime.',
        NodeAggregateCurrentlyExists::class => 'A node with this id already exists in live.',
        NodeAggregateDoesCurrentlyNotCoverDimensionSpacePoint::class => 'The node no longer exists in these dimensions in live.',
        NodeAggregateDoesCurrentlyNotCoverDimensionSpacePointSet::class => 'The node no longer exists in all of these dimensions in live.',
        NodeAggregateDoesCurrentlyNotOccupyDimensionSpacePoint::class => 'The node no longer exists in these dimensions in live.',
        DimensionSpacePointIsNotYetOccupied::class => 'The node no longer exists in these dimensions in live.',
        NodeAggregateIsDescendant::class => 'The move is no longer possible: the target is now inside the node itself.',
        NodeAggregateIsNoChild::class => 'The node is no longer a child of the expected parent in live.',
        NodeAggregateIsNoSibling::class => 'The neighbour node used for the position is no longer next to it in live.',
        NodeNameIsAlreadyCovered::class => 'Another node with the same name now exists at this place in live.',
        NodeConstraintException::class => 'This node is not allowed at this place according to the node types.',
        NodeTypeNotFound::class => 'The node type of this change does not exist (any more).',
        PropertyCannotBeSet::class => 'A property of this change cannot be set on the node in live.',
        ReferenceCannotBeSet::class => 'A reference of this change cannot be set on the node in live.',
        TetheredNodeAggregateCannotBeRemoved::class => 'The node is a fixed part of its parent and cannot be removed.',
    ];

    /**
     * Publishes the pending changes of $workspaceName to its base workspace. With a $site (site node name) only the
     * changes of that site are published; the changes of other sites stay in the workspace. Without it the changes of
     * all sites are published (the content repository of the default site). $dimensions (completed with the defaults
     * of the site, [] = all dimensions) limits the publishing to the changes made in those dimensions; a node that
     * also has pending changes in other dimensions is skipped and reported in "skippedNodes".
     *
     * Editor access (this contract method): a workspace without anything to publish is 0 published nodes, as on
     * Neos 8. A publish Neos refuses (no write permission on the workspace or its base, e.g. a RestrictedEditor and
     * live) is Flow's AccessDeniedException (EditorAccessGuard). A publish that conflicts with changes published to
     * the base workspace in the meantime (Neos rebases while publishing; only a conflict fails) is a 409 that points
     * to neos_sync_workspace; nothing is published then. Other failures of the content repository are let through.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, publishedNodes: int, workspace: string, site: ?string, targetWorkspace: string, dimensions?: array<string, string>, skippedNodes?: array<int, array<string, mixed>>}
     * @throws BridgeException 404 unknown workspace or site, 400 invalid dimensions, 409 conflicts with the base
     */
    public function publish(string $workspaceName, ?string $site, array $dimensions = []): array
    {
        $this->nodeLocator->requireEditorAccessSite($site);
        try {
            return $this->guard->run(fn (): array => $this->publishInSite($site, $workspaceName, $dimensions));
        } catch (WorkspaceRebaseFailed $exception) {
            $conflicts = $this->describeConflicts($exception->conflictingEvents, $workspaceName);
            throw new BridgeException(409, sprintf(
                'Nothing was published: the AI workspace has changes that conflict with changes published to live in the meantime (%s). Call neos_sync_workspace to list the conflicting nodes, tell the user what would be lost, and only force on their explicit request.',
                self::nodeList($conflicts)
            ), ['conflicts' => $conflicts], 'Conflict');
        } catch (PartialWorkspaceRebaseFailed $exception) {
            // Neos throws this only for an up-to-date workspace whose filtered publish (site or dimensions) cannot be
            // separated from other pending changes it depends on: synchronising does not help here
            $conflicts = $this->describeConflicts($exception->conflictingEvents, $workspaceName);
            throw new BridgeException(409, sprintf(
                'Nothing was published: these changes depend on other pending changes in the AI workspace (%s). Publish without the site/dimensions filter, or publish the related changes together.',
                self::nodeList($conflicts)
            ), ['conflicts' => $conflicts], 'Conflict');
        } catch (WorkspaceCommandSkipped $exception) {
            // Neos 9 refuses to publish a workspace without changes (only reached without site and dimensions: with
            // either of them nothing to publish is 0 already)
            if ($exception->getCode() !== 1730463156) {
                throw $exception;
            }
            return [
                'success' => true,
                'publishedNodes' => 0,
                'workspace' => $workspaceName,
                'site' => null,
                'targetWorkspace' => 'live',
            ];
        }
    }

    /**
     * publish() as the REST bridge answers: nothing to publish is 0 published nodes, a workspace without a base
     * workspace (live) is a 400; other failures of the content repository are let through, as the REST bridge always
     * did.
     *
     * @param array<string, string> $dimensions
     * @return array{success: bool, publishedNodes: int, workspace: string, site: ?string, targetWorkspace: string, dimensions?: array<string, string>, skippedNodes?: array<int, array<string, mixed>>}
     * @throws BridgeException 404 unknown workspace or site, 400 invalid dimensions or a workspace without base workspace
     */
    public function publishInSite(?string $site, string $workspaceName, array $dimensions = []): array
    {
        $this->nodeLocator->select($site, $dimensions);
        if (!$this->crService->workspaceExists($workspaceName)) {
            throw new BridgeException(404, 'Workspace not found: ' . $workspaceName, [], 'Not Found');
        }
        if ($this->crService->isRootWorkspace($workspaceName)) {
            throw new BridgeException(400, sprintf("Workspace '%s' has no base workspace and cannot be published.", $workspaceName), [], 'Bad Request');
        }

        $selectedSite = $this->crService->hasSelectedSite() ? $this->crService->getCurrentSite() : null;
        $skipped = [];
        if ($this->crService->hasRequestedDimensions()) {
            $result = $this->crService->publishRequestedDimensions($workspaceName, $selectedSite);
            $count = $result['published'];
            $skipped = $result['skipped'];
        } else {
            $count = $this->crService->publishWorkspace($workspaceName, $selectedSite);
        }

        $value = [
            'success' => true,
            'publishedNodes' => $count,
            'workspace' => $workspaceName,
            'site' => $selectedSite?->getNodeName()->value,
            'targetWorkspace' => 'live',
        ];
        if ($this->crService->hasRequestedDimensions()) {
            $value['dimensions'] = $this->crService->getDefaultDimensionSpacePoint()->coordinates;
            $value['skippedNodes'] = $skipped;
        }
        return $value;
    }

    /**
     * Whether syncWorkspace() works on this Neos line: yes in Neos 9 (rebasing a workspace is a content repository
     * command).
     */
    public function supportsSync(): bool
    {
        return true;
    }

    /**
     * Rebases $workspaceName onto its base workspace (Neos 9: the content repository command RebaseWorkspace, in the
     * content repository of the default site, which is where Editor access keeps the AI workspace).
     *
     * - "up-to-date": the workspace already contains every change of its base; nothing happens (also with $force).
     * - "rebased": the workspace was rebased; "discarded" lists what $force dropped ([] without conflicts).
     * - "conflicts" (only without $force): some changes of the workspace cannot be applied to the current base;
     *   the content of the workspace is not changed (Neos' rebase strategy "fail": same content stream, same changes;
     *   Neos 9.2 writes no event, Neos 9.0/9.1 close and reopen the content stream of the workspace), "conflicts" lists
     *   them.
     *
     * With $force the conflicts are determined first (rebase with strategy "fail"), then the workspace is rebased with
     * strategy "force", which drops the conflicting changes; those are returned as "discarded".
     *
     * Each conflict: the node aggregate id (null for a change that is not about one node), a label (of the node in the
     * workspace, else in its base, else the id) and the reason Neos gives.
     *
     * Refused by Neos (no write permission on the workspace) is Flow's AccessDeniedException (EditorAccessGuard).
     *
     * @return array{status: 'up-to-date'|'rebased'|'conflicts', conflicts: list<array{nodeAggregateId: ?string, label: string, reason: string}>, discarded: list<array{nodeAggregateId: ?string, label: string, reason: string}>}
     * @throws BridgeException 404 unknown workspace
     */
    public function syncWorkspace(string $workspaceName, bool $force): array
    {
        $this->nodeLocator->select(null, []);
        return $this->guard->run(function () use ($workspaceName, $force): array {
            $contentRepository = $this->crService->getContentRepository();
            $name = WorkspaceName::fromString($workspaceName);
            $workspace = $contentRepository->findWorkspaceByName($name);
            if ($workspace === null) {
                throw new BridgeException(404, 'Workspace not found: ' . $workspaceName, [], 'Not Found');
            }
            if ($workspace->status === WorkspaceStatus::UP_TO_DATE) {
                return self::syncResult('up-to-date');
            }
            $conflicts = [];
            try {
                $contentRepository->handle(RebaseWorkspace::create($name));
                return self::syncResult('rebased');
            } catch (WorkspaceCommandSkipped) {
                return self::syncResult('up-to-date');
            } catch (WorkspaceRebaseFailed $exception) {
                $conflicts = $this->describeConflicts($exception->conflictingEvents, $workspaceName);
                if (!$force) {
                    return self::syncResult('conflicts', $conflicts);
                }
            }
            $contentRepository->handle(RebaseWorkspace::create($name)->withErrorHandlingStrategy(RebaseErrorHandlingStrategy::STRATEGY_FORCE));
            return self::syncResult('rebased', [], $conflicts);
        });
    }

    /**
     * @param list<array{nodeAggregateId: ?string, label: string, reason: string}> $conflicts
     * @param list<array{nodeAggregateId: ?string, label: string, reason: string}> $discarded
     * @return array{status: 'up-to-date'|'rebased'|'conflicts', conflicts: list<array{nodeAggregateId: ?string, label: string, reason: string}>, discarded: list<array{nodeAggregateId: ?string, label: string, reason: string}>}
     */
    private static function syncResult(string $status, array $conflicts = [], array $discarded = []): array
    {
        return ['status' => $status, 'conflicts' => $conflicts, 'discarded' => $discarded];
    }

    /**
     * The conflicts of a failed rebase or publish, one per node and reason.
     *
     * @return list<array{nodeAggregateId: ?string, label: string, reason: string}>
     */
    private function describeConflicts(ConflictingEvents $conflictingEvents, string $workspaceName): array
    {
        $conflicts = [];
        foreach ($conflictingEvents as $conflictingEvent) {
            /** @var ConflictingEvent $conflictingEvent */
            $nodeAggregateId = $conflictingEvent->getAffectedNodeAggregateId();
            $reason = $this->conflictReason($conflictingEvent->getException(), $nodeAggregateId);
            $key = ($nodeAggregateId?->value ?? '') . "\0" . $reason;
            if (isset($conflicts[$key])) {
                continue;
            }
            $conflicts[$key] = [
                'nodeAggregateId' => $nodeAggregateId?->value,
                'label' => $nodeAggregateId !== null ? $this->labelOf($nodeAggregateId, $workspaceName) : 'Change without a node',
                'reason' => $reason,
            ];
        }
        return array_values($conflicts);
    }

    /**
     * "label (id), …" for a 409 message.
     *
     * @param list<array{nodeAggregateId: ?string, label: string, reason: string}> $conflicts
     */
    private static function nodeList(array $conflicts): string
    {
        return implode(', ', array_map(static fn (array $conflict): string => $conflict['nodeAggregateId'] !== null ? sprintf('"%s" (%s)', $conflict['label'], $conflict['nodeAggregateId']) : $conflict['label'], $conflicts));
    }

    /**
     * A short reason for a conflict, for the model and the user. The content repository's simulator turns any exception
     * into a conflict (also e.g. a database error), so its text is never passed on: known exceptions of the content
     * repository get a fixed sentence, anything else a generic one; the original text is logged (info).
     */
    private function conflictReason(\Throwable $exception, ?NodeAggregateId $nodeAggregateId): string
    {
        $this->logger->info(sprintf('Editor access: conflict for node %s: %s: %s', $nodeAggregateId?->value ?? '-', $exception::class, $exception->getMessage()));
        foreach (self::CONFLICT_REASONS as $className => $reason) {
            if ($exception instanceof $className) {
                return $reason;
            }
        }
        return 'Neos could not apply this change to the current live content.';
    }

    /**
     * The label of a node in the workspace (any dimension), else in its base workspace, else its id.
     */
    private function labelOf(NodeAggregateId $nodeAggregateId, string $workspaceName): string
    {
        $contentRepository = $this->crService->getContentRepository();
        $workspace = $contentRepository->findWorkspaceByName(WorkspaceName::fromString($workspaceName));
        foreach ([$workspace?->workspaceName, $workspace?->baseWorkspaceName] as $name) {
            if ($name === null) {
                continue;
            }
            try {
                $nodeAggregate = $contentRepository->getContentGraph($name)->findNodeAggregateById($nodeAggregateId);
                foreach ($nodeAggregate?->getNodes() ?? [] as $node) {
                    $label = trim($this->nodeLabelGenerator->getLabel($node));
                    if ($label !== '') {
                        return $label;
                    }
                }
            } catch (\Throwable) {
                // not readable there: try the next workspace
            }
        }
        return $nodeAggregateId->value;
    }
}
