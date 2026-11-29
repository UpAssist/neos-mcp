<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Doctrine\ORM\EntityManagerInterface;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\WorkspaceModification\Command\DeleteWorkspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Policy\PolicyService;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\WorkspaceClassification;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspacePermissions;
use Neos\Neos\Domain\Model\WorkspaceRole;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignment;
use Neos\Neos\Domain\Model\WorkspaceRoleAssignments;
use Neos\Neos\Domain\Model\WorkspaceRoleSubjectType;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use Neos\Party\Domain\Model\PersonName;
use Neos\Party\Domain\Repository\PartyRepository;
use Neos\Party\Domain\Service\PartyService;
use Neos\Utility\ObjectAccess;
use Psr\Log\AbstractLogger;
use UpAssist\Neos\Mcp\Domain\Model\AiWorkspaceRecord;
use UpAssist\Neos\Mcp\Service\AiWorkspaceRecords;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * The private AI workspace per user on Neos 9: `mcp-<hash>`, base live, a shared workspace whose only role assignment
 * is MANAGER for the user (what the Workspaces module creates for visibility "private"). The service runs as the
 * logged-in editor: no authorization checks are switched off.
 */
class AiWorkspaceServiceTest extends ContentRepositoryTestCase
{
    protected $testableSecurityEnabled = true;

    private AiWorkspaceService $service;

    private WorkspaceService $workspaceService;

    private AbstractLogger $logger;

    private mixed $originalLogger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('editor', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('admin', ['Neos.Neos:Administrator']);
        $this->service = $this->objectManager->get(AiWorkspaceService::class);
        $this->workspaceService = $this->objectManager->get(WorkspaceService::class);
        $this->logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string)$level, (string)$message, $context];
            }
        };
        $this->originalLogger = ObjectAccess::getProperty($this->service, 'logger', true);
        ObjectAccess::setProperty($this->service, 'logger', $this->logger, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->originalLogger)) {
            ObjectAccess::setProperty($this->service, 'logger', $this->originalLogger, true);
        }
        parent::tearDown();
    }

    /**
     * @test
     */
    public function testCreatesWorkspaceOnFirstCall(): void
    {
        $user = $this->user('editor');
        $expected = 'mcp-' . substr(hash('sha256', $this->persistenceManager->getIdentifierByObject($user)), 0, 24);
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($expected)));

        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);

        self::assertSame($expected, $name);
        self::assertSame($name, $this->service->workspaceNameFor($user));
        self::assertMatchesRegularExpression('/^mcp-[0-9a-f]{24}$/', $name);
        self::assertLessThanOrEqual(WorkspaceName::MAX_LENGTH, strlen($name));
        self::assertSame(36, WorkspaceName::MAX_LENGTH);

        $workspace = $this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name));
        self::assertNotNull($workspace);
        self::assertSame('live', $workspace->baseWorkspaceName?->value);

        $metadata = $this->workspaceService->getWorkspaceMetadata($this->contentRepositoryId(), WorkspaceName::fromString($name));
        self::assertSame("AI \u{2013} Editor Tester", $metadata->title->value);
        self::assertSame('AI-assisted changes for Editor Tester, pending review', $metadata->description->value);
        self::assertSame(WorkspaceClassification::SHARED, $metadata->classification);
        // No owner in the metadata: Neos 9 allows one owned (personal) workspace per user, and that is the editor's own.
        self::assertNull($metadata->ownerUserId);

        self::assertSame([['USER', $user->getId()->value, 'MANAGER']], $this->assignments($name));
        $this->assertPermissions('editor', $name, read: true, write: true, manage: true);

        // Provenance: written right after the workspace was created.
        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name, $user->getId()->value]], $this->records());
        self::assertSame([], $this->logger->records);
    }

    /**
     * The tools ask for the AI workspace before they select the site of the call (shared tool code), so the AI
     * workspace always lives in the content repository of the default site, whatever site an earlier call in the same
     * process selected (multi content repository: a known limit, see the Task 7 report).
     *
     * @test
     */
    public function testWorkspaceLivesInTheContentRepositoryOfTheDefaultSiteWhateverSiteIsSelected(): void
    {
        $site = new \Neos\Neos\Domain\Model\Site('other-cr-site');
        $site->setName('Zzz Other CR'); // sorts after "Test Site", which stays the default site
        $site->setState(\Neos\Neos\Domain\Model\Site::STATE_ONLINE);
        $site->setSiteResourcesPackageKey('UpAssist.Neos.Mcp');
        $this->objectManager->get(\Neos\Neos\Domain\Repository\SiteRepository::class)->add($site);
        $this->persistenceManager->persistAll();
        $contentRepositoryService = $this->objectManager->get(\UpAssist\Neos\Mcp\Service\ContentRepositoryService::class);
        // as an earlier call (or request in a long-running process) could have left it
        $contentRepositoryService->selectSite('other-cr-site');
        self::assertSame('mcp_test_other', $contentRepositoryService->getContentRepositoryId()->value);

        $this->authenticateAs('editor');
        try {
            $name = $this->service->ensureNameFor($this->user('editor'));
        } finally {
            $contentRepositoryService->selectSite(null);
        }

        self::assertNotNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));
        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name, $this->user('editor')->getId()->value]], $this->records());
        // and again (adoption reads the same content repository)
        $contentRepositoryService->selectSite('other-cr-site');
        try {
            self::assertSame($name, $this->service->ensureNameFor($this->user('editor')));
        } finally {
            $contentRepositoryService->selectSite(null);
        }
    }

    /**
     * @test
     */
    public function testIdempotent(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $first = $this->service->ensureNameFor($user);
        $contentStreamId = $this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($first))?->currentContentStreamId;
        $second = $this->service->ensureNameFor($user);

        self::assertSame($first, $second);
        self::assertSame(1, $this->countWorkspacesNamed($first));
        self::assertTrue($contentStreamId?->equals($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($second))->currentContentStreamId));
        self::assertSame([['USER', $user->getId()->value, 'MANAGER']], $this->assignments($second));
    }

    /**
     * @test
     */
    public function testRecreatedAfterDeletion(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);

        // As the Workspaces module does it: an administrator deletes the workspace with Neos' WorkspaceService.
        $this->authenticateAs('admin');
        $this->workspaceService->deleteWorkspace($this->contentRepositoryId(), WorkspaceName::fromString($name));
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));

        // The record goes with the workspace (catch-up hook), so it can never vouch for a later workspace of that name.
        self::assertSame([], $this->records());

        $this->authenticateAs('editor');
        self::assertSame($name, $this->service->ensureNameFor($user));

        // A fresh record for the new workspace.
        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name, $user->getId()->value]], $this->records());
        self::assertSame('live', $this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name))?->baseWorkspaceName?->value);
        self::assertSame([['USER', $user->getId()->value, 'MANAGER']], $this->assignments($name));
        self::assertSame("AI \u{2013} Editor Tester", $this->workspaceService->getWorkspaceMetadata($this->contentRepositoryId(), WorkspaceName::fromString($name))->title->value);
        $this->assertPermissions('editor', $name, read: true, write: true, manage: true);
    }

    /**
     * @test
     */
    public function testDifferentUsersGetDifferentWorkspaces(): void
    {
        self::assertNotSame($this->service->workspaceNameFor($this->user('editor')), $this->service->workspaceNameFor($this->user('other')));
    }

    /**
     * @test
     */
    public function testOtherEditorCannotRead(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));

        $this->assertPermissions('other', $name, read: false, write: false, manage: false);
    }

    /**
     * @test
     */
    public function testAdministratorCanManageButNotRead(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));

        $this->assertPermissions('admin', $name, read: false, write: false, manage: true);
    }

    /**
     * Review Focus 2: unlike the developer workspace `mcp` (Neos.Neos:Editor COLLABORATOR), no group gets a role.
     *
     * @test
     */
    public function testNoGroupRoleAssigned(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));

        $assignments = $this->workspaceService->getWorkspaceRoleAssignments($this->contentRepositoryId(), WorkspaceName::fromString($name));
        foreach ($assignments as $assignment) {
            self::assertNotSame(WorkspaceRoleSubjectType::GROUP, $assignment->subject->type, 'group role ' . $assignment->subject->value);
        }
        self::assertCount(1, $assignments);

        // Every group of an editor, without the user: no permission at all.
        $policyService = $this->objectManager->get(PolicyService::class);
        $roles = [];
        foreach (['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess', 'Neos.Neos:Administrator'] as $identifier) {
            $role = $policyService->getRole($identifier);
            $roles[$identifier] = $role;
            foreach ($role->getAllParentRoles() as $parent) {
                $roles[$parent->getIdentifier()] = $parent;
            }
        }
        unset($roles['Neos.Neos:Administrator']);
        $permissions = $this->objectManager->get(ContentRepositoryAuthorizationService::class)
            ->getWorkspacePermissions($this->contentRepositoryId(), WorkspaceName::fromString($name), array_values($roles), null);
        self::assertFalse($permissions->read);
        self::assertFalse($permissions->write);
        self::assertFalse($permissions->manage);
    }

    /**
     * @test
     */
    public function testNameIsStableWhenUserIsRenamed(): void
    {
        $user = $this->user('editor');
        $before = $this->service->workspaceNameFor($user);
        $this->authenticateAs('editor');
        self::assertSame($before, $this->service->ensureNameFor($user));

        $user->setName(new PersonName('', 'Renamed', '', 'Person'));
        $this->objectManager->get(PartyRepository::class)->update($user);
        $this->persistenceManager->persistAll();

        self::assertSame($before, $this->service->workspaceNameFor($user));
        self::assertSame($before, $this->service->ensureNameFor($user));
        self::assertSame(1, $this->countWorkspacesNamed($before));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function foreignWorkspaces(): array
    {
        $cases = [
            'the right shape (squatting)' => 'lookalike',
            'another user is manager' => 'otherManager',
            'the user and a group' => 'userAndGroup',
            'the user as collaborator' => 'userCollaborator',
            'no role at all' => 'noRoles',
            'another base than live' => 'otherBase',
            'personal workspace of another user' => 'personalOfOther',
        ];
        $result = [];
        foreach ($cases as $label => $case) {
            $result[$label . ', no record'] = [$case, false];
            if ($case !== 'lookalike') {
                // a record does not make a workspace of the wrong shape ours
                $result[$label . ', with record'] = [$case, true];
            }
        }
        return $result;
    }

    /**
     * A workspace of that name that this package did not create for this user, or that is not exactly the user's AI
     * workspace, is never adopted, and stays as it is.
     *
     * @test
     * @dataProvider foreignWorkspaces
     */
    public function testRefusesForeignWorkspaceOfThatName(string $case, bool $withRecord): void
    {
        $user = $this->user('editor');
        $name = WorkspaceName::fromString($this->service->workspaceNameFor($user));
        $this->createForeignWorkspace($case, $name, $user, $this->user('other'));
        if ($withRecord) {
            $this->insertRecord($name->value, $user->getId()->value);
        }
        $before = $this->snapshot($name->value);

        $this->assertRefused($name->value);

        self::assertSame($before, $this->snapshot($name->value));
    }

    /**
     * The attack the provenance record closes: on Neos 9.2 an editor can create a shared workspace with the victim's
     * AI workspace name and title, assign the victim MANAGER and remove themselves, after first creating a workspace on
     * top of it (so that they could keep reading it by rebasing). The shape is perfect; there is no record.
     *
     * @test
     */
    public function testSquattedWorkspaceWithTheRightShapeIsNotAdopted(): void
    {
        $victim = $this->user('editor');
        $attacker = $this->user('other');
        $name = WorkspaceName::fromString($this->service->workspaceNameFor($victim));
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($name, $victim, $attacker): void {
            $crId = $this->contentRepositoryId();
            $this->workspaceService->createSharedWorkspace($crId, $name, WorkspaceTitle::fromString($this->service->workspaceTitleFor($victim)), WorkspaceDescription::fromString(''), WorkspaceName::forLive(), WorkspaceRoleAssignments::create(
                WorkspaceRoleAssignment::createForUser($victim->getId(), WorkspaceRole::MANAGER),
                WorkspaceRoleAssignment::createForUser($attacker->getId(), WorkspaceRole::MANAGER),
            ));
            $this->workspaceService->createSharedWorkspace($crId, WorkspaceName::fromString('attacker-on-top'), WorkspaceTitle::fromString('x'), WorkspaceDescription::fromString(''), $name, WorkspaceRoleAssignments::createForPrivateWorkspace($attacker->getId()));
            $this->workspaceService->unassignWorkspaceRole($crId, $name, \Neos\Neos\Domain\Model\WorkspaceRoleSubject::createForUser($attacker->getId()));
        });
        self::assertSame([['USER', $victim->getId()->value, 'MANAGER']], $this->assignments($name->value));
        $before = $this->snapshot($name->value);

        $this->assertRefused($name->value);

        self::assertSame($before, $this->snapshot($name->value));
        self::assertSame([], $this->records());
    }

    /**
     * After a legitimate creation nobody else can put a workspace on top of it (which would let them read it).
     *
     * @test
     */
    public function testOtherEditorCannotCreateAWorkspaceOnTopOfIt(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));

        $this->authenticateAs('other');
        try {
            $this->workspaceService->createSharedWorkspace($this->contentRepositoryId(), WorkspaceName::fromString('attacker-on-top'), WorkspaceTitle::fromString('x'), WorkspaceDescription::fromString(''), WorkspaceName::fromString($name), WorkspaceRoleAssignments::createForPrivateWorkspace($this->user('other')->getId()));
            self::fail('Expected AccessDenied');
        } catch (AccessDenied $exception) {
            self::assertStringContainsString('Missing "read" permissions for base workspace "' . $name . '"', $exception->getMessage());
        }
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString('attacker-on-top')));
    }

    /**
     * A record for user A does not make a workspace of user B's name B's (nor A's) AI workspace.
     *
     * @test
     */
    public function testRecordOfAnotherUserDoesNotAllowAdoption(): void
    {
        $userA = $this->user('other');
        $userB = $this->user('editor');
        $name = WorkspaceName::fromString($this->service->workspaceNameFor($userB));
        $this->createForeignWorkspace('lookalike', $name, $userB, $userA);
        $this->insertRecord($name->value, $userA->getId()->value);
        $before = $this->snapshot($name->value);

        $this->assertRefused($name->value);

        self::assertSame($before, $this->snapshot($name->value));
        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name->value, $userA->getId()->value]], $this->records());
    }

    /**
     * Two first calls in parallel: request B finds the workspace request A has just created, before A stored its
     * record. B reads the record again (the workspace is seconds old) and adopts it once A's record is there: no 409,
     * no squatting warning.
     *
     * @test
     */
    public function testParallelFirstCallWaitsForTheRecordOfAJustCreatedWorkspace(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);
        $this->logger->records = [];

        // request A has not stored its record yet when B reads it the first time
        $records = $this->recordsDouble(1);
        $original = ObjectAccess::getProperty($this->service, 'records', true);
        ObjectAccess::setProperty($this->service, 'records', $records, true);
        try {
            self::assertSame($name, $this->service->ensureNameFor($user));
        } finally {
            ObjectAccess::setProperty($this->service, 'records', $original, true);
        }
        self::assertSame(2, $records->finds, 'read once more after the first miss');
        self::assertSame([], $this->logger->records);
    }

    /**
     * A just-created workspace whose record never appears is refused after the bounded wait (2 retries, 200 ms apart).
     *
     * @test
     */
    public function testJustCreatedWorkspaceWithoutRecordIsRefusedAfterTheWait(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);

        $records = $this->recordsDouble(PHP_INT_MAX);
        $original = ObjectAccess::getProperty($this->service, 'records', true);
        ObjectAccess::setProperty($this->service, 'records', $records, true);
        $start = microtime(true);
        try {
            $this->assertRefused($name);
        } finally {
            ObjectAccess::setProperty($this->service, 'records', $original, true);
        }
        self::assertSame(1 + AiWorkspaceService::RECORD_RETRIES, $records->finds);
        self::assertGreaterThanOrEqual(AiWorkspaceService::RECORD_RETRIES * AiWorkspaceService::RECORD_RETRY_MICROSECONDS / 1e6, microtime(true) - $start);
    }

    /**
     * Only a missing record is waited for: a record of another user is refused at once, also right after creation.
     *
     * @test
     */
    public function testOtherRefusalsDoNotWait(): void
    {
        $userA = $this->user('other');
        $userB = $this->user('editor');
        $name = WorkspaceName::fromString($this->service->workspaceNameFor($userB));
        $this->createForeignWorkspace('lookalike', $name, $userB, $userA);
        $this->insertRecord($name->value, $userA->getId()->value);

        $records = $this->recordsDouble(0);
        $original = ObjectAccess::getProperty($this->service, 'records', true);
        ObjectAccess::setProperty($this->service, 'records', $records, true);
        try {
            $this->assertRefused($name->value);
        } finally {
            ObjectAccess::setProperty($this->service, 'records', $original, true);
        }
        self::assertSame(1, $records->finds);
    }

    /**
     * The real records, except that the first $misses reads find nothing (a record not stored yet); counts the reads.
     */
    private function recordsDouble(int $misses): AiWorkspaceRecords
    {
        $records = new class ($misses) extends AiWorkspaceRecords {
            public int $finds = 0;

            public function __construct(private readonly int $misses)
            {
            }

            public function find(\Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName): ?array
            {
                return ++$this->finds <= $this->misses ? null : parent::find($contentRepositoryId, $workspaceName);
            }
        };
        ObjectAccess::setProperty($records, 'entityManager', $this->objectManager->get(EntityManagerInterface::class), true);
        return $records;
    }

    /**
     * The 9.2 squat after a deletion: the victim's AI workspace is deleted (here by the victim, who is MANAGER, as the
     * 409 guidance suggests), and before the victim's next call another editor creates the same name in the perfect
     * shape, with a workspace of their own on top. Without a record of its own it is never adopted.
     *
     * @test
     */
    public function testSquatAfterDeletionIsNotAdopted(): void
    {
        $victim = $this->user('editor');
        $attacker = $this->user('other');
        $this->authenticateAs('editor');
        $name = WorkspaceName::fromString($this->service->ensureNameFor($victim));
        $this->workspaceService->deleteWorkspace($this->contentRepositoryId(), $name);
        self::assertSame([], $this->records());

        $this->authenticateAs('other');
        $this->workspaceService->createSharedWorkspace($this->contentRepositoryId(), $name, WorkspaceTitle::fromString($this->service->workspaceTitleFor($victim)), WorkspaceDescription::fromString(''), WorkspaceName::forLive(), WorkspaceRoleAssignments::create(
            WorkspaceRoleAssignment::createForUser($victim->getId(), WorkspaceRole::MANAGER),
            WorkspaceRoleAssignment::createForUser($attacker->getId(), WorkspaceRole::MANAGER),
        ));
        $this->workspaceService->createSharedWorkspace($this->contentRepositoryId(), WorkspaceName::fromString('attacker-on-top'), WorkspaceTitle::fromString('x'), WorkspaceDescription::fromString(''), $name, WorkspaceRoleAssignments::createForPrivateWorkspace($attacker->getId()));
        $this->workspaceService->unassignWorkspaceRole($this->contentRepositoryId(), $name, \Neos\Neos\Domain\Model\WorkspaceRoleSubject::createForUser($attacker->getId()));
        self::assertSame([['USER', $victim->getId()->value, 'MANAGER']], $this->assignments($name->value));
        $before = $this->snapshot($name->value);

        $this->assertRefused($name->value);

        self::assertSame($before, $this->snapshot($name->value));
        self::assertSame([], $this->records());
    }

    /**
     * Any removal path removes the record: also a raw DeleteWorkspace command, which leaves Neos' metadata behind.
     *
     * @test
     */
    public function testRecordIsRemovedWithTheWorkspaceOnEveryPath(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));
        self::assertCount(1, $this->records());

        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($name): void {
            $this->contentRepository()->handle(DeleteWorkspace::create(WorkspaceName::fromString($name)));
        });

        self::assertSame([], $this->records());
    }

    /**
     * Replaying an old WorkspaceWasRemoved (projection replay) leaves the record of a workspace created later alone.
     *
     * @test
     */
    public function testOlderRemovalDoesNotRemoveANewerRecord(): void
    {
        $this->authenticateAs('editor');
        $name = WorkspaceName::fromString($this->service->ensureNameFor($this->user('editor')));
        $records = $this->objectManager->get(AiWorkspaceRecords::class);

        $records->removeAfterWorkspaceRemoval($this->contentRepositoryId(), $name, new \DateTimeImmutable('2020-01-01 00:00:00'));
        self::assertCount(1, $this->records());

        $records->removeAfterWorkspaceRemoval($this->contentRepositoryId(), $name, new \DateTimeImmutable('+1 second'));
        self::assertSame([], $this->records());
    }

    /**
     * Without the table (migration missing), removing a workspace still works: the hook logs, it does not throw. The
     * AI workspace is then neither created nor adopted: 503, nothing created.
     *
     * @test
     */
    public function testMissingRecordTableBreaksNeitherDeletionNorGivesA500(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement('DROP TABLE upassist_neos_mcp_aiworkspace');

        $this->authenticateAs('admin');
        $this->workspaceService->deleteWorkspace($this->contentRepositoryId(), WorkspaceName::fromString($name));
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));

        $this->authenticateAs('editor');
        $this->logger->records = [];
        try {
            $this->service->ensureNameFor($this->user('editor'));
            self::fail('Expected a BridgeException');
        } catch (BridgeException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertSame('The AI workspace cannot be set up right now. Ask an administrator to run the database migrations.', $exception->getMessage());
        }
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));
        self::assertSame('warning', $this->logger->records[0][0] ?? null);
        self::assertSame($name, $this->logger->records[0][2]['workspace'] ?? null);
    }

    /**
     * Created, but the record cannot be stored: without it the workspace would never be adopted, so say so clearly.
     *
     * @test
     */
    public function testRecordThatCannotBeStoredGivesAClearConflict(): void
    {
        $user = $this->user('editor');
        $name = $this->service->workspaceNameFor($user);
        $original = ObjectAccess::getProperty($this->service, 'records', true);
        $failing = new class extends AiWorkspaceRecords {
            public function add(\Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, string $userId, \DateTimeImmutable $createdAt, string $creationEventId, int $creationSequenceNumber): void
            {
                throw new \RuntimeException('disk full');
            }
        };
        ObjectAccess::setProperty($failing, 'entityManager', $this->objectManager->get(EntityManagerInterface::class), true);
        ObjectAccess::setProperty($this->service, 'records', $failing, true);
        try {
            $this->authenticateAs('editor');
            $this->logger->records = [];
            try {
                $this->service->ensureNameFor($user);
                self::fail('Expected a BridgeException');
            } catch (BridgeException $exception) {
                self::assertSame(409, $exception->getStatusCode());
                self::assertSame("Workspace '{$name}' was created, but its record could not be stored. Ask an administrator to delete the workspace '{$name}'.", $exception->getMessage());
            }
        } finally {
            ObjectAccess::setProperty($this->service, 'records', $original, true);
        }
        self::assertNotNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));
        self::assertSame([], $this->records());
        self::assertSame('warning', $this->logger->records[0][0] ?? null);
        self::assertStringNotContainsString('disk full', $this->logger->records[0][1]);
        self::assertSame($name, $this->logger->records[0][2]['workspace'] ?? null);

        // and from now on it is refused like any workspace without a record
        $this->assertRefused($name);
    }

    /**
     * Partial migration (the binding columns are missing): the existing AI workspace's record cannot be read. That is
     * the "run the database migrations" 503, not a 409 that blames the workspace. `mcp:checkEditorAccess` names it.
     *
     * @test
     */
    public function testUnreadableRecordOfAnExistingWorkspaceGivesTheMigrations503(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));
        $records = $this->objectManager->get(AiWorkspaceRecords::class);
        self::assertNull($records->tableProblem());
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement('ALTER TABLE upassist_neos_mcp_aiworkspace DROP COLUMN creationsequencenumber');
        self::assertSame('table upassist_neos_mcp_aiworkspace lacks the columns creationsequencenumber', $records->tableProblem());

        $this->logger->records = [];
        try {
            $this->service->ensureNameFor($this->user('editor'));
            self::fail('Expected a BridgeException');
        } catch (BridgeException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertSame('The AI workspace cannot be set up right now. Ask an administrator to run the database migrations.', $exception->getMessage());
        }
        self::assertSame('warning', $this->logger->records[0][0] ?? null);
        self::assertSame($name, $this->logger->records[0][2]['workspace'] ?? null);

        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement('DROP TABLE upassist_neos_mcp_aiworkspace');
        self::assertSame('table upassist_neos_mcp_aiworkspace is missing', $records->tableProblem());
    }

    /**
     * Created, but storing the record fails with a database error (table not usable): the migrations 503, which also
     * names the workspace to delete afterwards (it has no record, so it would never be adopted).
     *
     * @test
     */
    public function testRecordThatCannotBeStoredForADatabaseErrorGivesTheMigrations503(): void
    {
        $user = $this->user('editor');
        $name = $this->service->workspaceNameFor($user);
        $original = ObjectAccess::getProperty($this->service, 'records', true);
        $failing = new class extends AiWorkspaceRecords {
            public function add(\Neos\ContentRepository\Core\SharedModel\ContentRepository\ContentRepositoryId $contentRepositoryId, WorkspaceName $workspaceName, string $userId, \DateTimeImmutable $createdAt, string $creationEventId, int $creationSequenceNumber): void
            {
                throw new \Doctrine\DBAL\Exception('Unknown column creationeventid');
            }
        };
        ObjectAccess::setProperty($failing, 'entityManager', $this->objectManager->get(EntityManagerInterface::class), true);
        ObjectAccess::setProperty($this->service, 'records', $failing, true);
        try {
            $this->authenticateAs('editor');
            $this->logger->records = [];
            try {
                $this->service->ensureNameFor($user);
                self::fail('Expected a BridgeException');
            } catch (BridgeException $exception) {
                self::assertSame(503, $exception->getStatusCode());
                self::assertSame("The AI workspace cannot be set up right now. Ask an administrator to run the database migrations and then delete the workspace '{$name}'.", $exception->getMessage());
            }
        } finally {
            ObjectAccess::setProperty($this->service, 'records', $original, true);
        }
        self::assertSame('warning', $this->logger->records[0][0] ?? null);
        self::assertStringContainsString('run the database migrations and then delete the workspace', $this->logger->records[0][1]);
        self::assertStringNotContainsString('Unknown column', $this->logger->records[0][1]);
    }

    /**
     * A stale record of another user, workspace gone: the workspace is created and the record now names this user.
     *
     * @test
     */
    public function testStaleRecordIsRefreshedOnCreate(): void
    {
        $user = $this->user('editor');
        $name = $this->service->workspaceNameFor($user);
        $this->insertRecord($name, $this->user('other')->getId()->value);

        $this->authenticateAs('editor');
        self::assertSame($name, $this->service->ensureNameFor($user));

        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name, $user->getId()->value]], $this->records());
        self::assertGreaterThan(new \DateTimeImmutable('2021-01-01'), $this->recordFor($name)?->getCreatedAt());
        $this->assertPermissions('editor', $name, read: true, write: true, manage: true);
    }

    /**
     * A stale record of this same user, workspace gone: it is deleted before creating, and a fresh one is written, so
     * a record only ever vouches for a workspace created in that request.
     *
     * @test
     */
    public function testStaleRecordOfTheSameUserIsReplacedOnCreate(): void
    {
        $user = $this->user('editor');
        $name = $this->service->workspaceNameFor($user);
        $this->insertRecord($name, $user->getId()->value);

        $this->authenticateAs('editor');
        self::assertSame($name, $this->service->ensureNameFor($user));

        self::assertSame([[self::CONTENT_REPOSITORY_ID, $name, $user->getId()->value]], $this->records());
        self::assertGreaterThan(new \DateTimeImmutable('2021-01-01'), $this->recordFor($name)?->getCreatedAt());
    }

    /**
     * Instance binding: the record names the WorkspaceWasCreated event this request produced.
     *
     * @test
     */
    public function testRecordIsBoundToTheCreationEvent(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));

        $event = $this->latestCreationEvent($name);
        self::assertNotNull($event);
        self::assertSame([$event['id'], (int)$event['sequencenumber']], $this->recordBinding($name));
    }

    /**
     * The workspace is used for writing and publishing (events on its workspace stream other than its creation): it
     * is still adopted.
     *
     * @test
     */
    public function testLegitimateRepeatedUseStillAdopts(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);
        $this->resetContentRuntimeState();
        $this->objectManager->get(\UpAssist\Neos\Mcp\Service\Content\ContentWriteService::class)->updateNodeProperty($name, self::ABOUT_ID, 'title', 'About by AI', []);
        $this->objectManager->get(\UpAssist\Neos\Mcp\Service\Content\PublishService::class)->publish($name, null, []);

        self::assertSame($name, $this->service->ensureNameFor($user));
        self::assertSame($name, $this->service->ensureNameFor($user));
        self::assertSame([], $this->logger->records);
    }

    /**
     * A failed (or missing) catch-up hook: the old record is back after the deletion, and another editor has created
     * the same name in the perfect shape. The record is bound to the old creation event: refused.
     *
     * @test
     */
    public function testRecreatedWorkspaceWithAStaleRecordIsRefused(): void
    {
        $victim = $this->user('editor');
        $this->authenticateAs('editor');
        $name = WorkspaceName::fromString($this->service->ensureNameFor($victim));
        $staleRow = $this->recordRow($name->value);
        $this->workspaceService->deleteWorkspace($this->contentRepositoryId(), $name);
        self::assertSame([], $this->records());
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->insert('upassist_neos_mcp_aiworkspace', $staleRow);

        $this->authenticateAs('other');
        $this->workspaceService->createSharedWorkspace($this->contentRepositoryId(), $name, WorkspaceTitle::fromString($this->service->workspaceTitleFor($victim)), WorkspaceDescription::fromString(''), WorkspaceName::forLive(), WorkspaceRoleAssignments::createForPrivateWorkspace($victim->getId()));
        $before = $this->snapshot($name->value);

        $this->assertRefused($name->value);

        self::assertSame($before, $this->snapshot($name->value));
    }

    /**
     * Pruning (cr:prune, site:pruneAll) removes events without a WorkspaceWasRemoved: no creation event to match.
     *
     * @test
     */
    public function testMissingCreationEventIsRefused(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'DELETE FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events WHERE stream = ?',
            ['Workspace:' . $name]
        );

        $this->assertRefused($name);
    }

    /**
     * Records from before the binding (existing rows after the migration) are unbound: refused.
     *
     * @test
     */
    public function testUnboundRecordIsRefused(): void
    {
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($this->user('editor'));
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            "UPDATE upassist_neos_mcp_aiworkspace SET creationeventid = '', creationsequencenumber = 0 WHERE workspacename = ?",
            [$name]
        );

        $this->assertRefused($name);
    }

    /**
     * Roles added later (the owner is MANAGER and may add some, an administrator may too) make it no longer the AI
     * workspace: refused, not repaired.
     *
     * @test
     */
    public function testExtraRoleAddedLaterIsRefused(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);
        $this->workspaceService->assignWorkspaceRole($this->contentRepositoryId(), WorkspaceName::fromString($name), WorkspaceRoleAssignment::createForGroup('Neos.Neos:Editor', WorkspaceRole::VIEWER));

        $this->assertRefused($name);
    }

    /**
     * Deleted without Neos' WorkspaceService (only the content repository workspace): Neos' metadata and roles stay
     * behind, so creating it again cannot store them. A clear 409 instead of a database error.
     *
     * @test
     */
    public function testLeftoverMetadataGivesAClearConflict(): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $name = $this->service->ensureNameFor($user);
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($name): void {
            $this->contentRepository()->handle(DeleteWorkspace::create(WorkspaceName::fromString($name)));
        });
        self::assertNull($this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name)));
        self::assertSame([], $this->records());

        $this->authenticateAs('editor');
        $this->logger->records = [];
        try {
            $this->service->ensureNameFor($user);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $exception) {
            self::assertSame(409, $exception->getStatusCode());
            self::assertSame("Workspace '{$name}' exists but is not the AI workspace of this user. Ask an administrator to remove or rename the workspace '{$name}'.", $exception->getMessage());
        }
        self::assertSame('warning', $this->logger->records[0][0] ?? null);
        self::assertSame($name, $this->logger->records[0][2]['workspace'] ?? null);
    }

    private function createForeignWorkspace(string $case, WorkspaceName $name, User $user, User $other): void
    {
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($case, $name, $user, $other): void {
            $crId = $this->contentRepositoryId();
            $title = WorkspaceTitle::fromString('Foreign');
            $description = WorkspaceDescription::fromString('');
            match ($case) {
                'lookalike' => $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::createForPrivateWorkspace($user->getId())),
                'otherManager' => $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::createForPrivateWorkspace($other->getId())),
                'userAndGroup' => $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::createForSharedWorkspace($user->getId())),
                'userCollaborator' => $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::create(WorkspaceRoleAssignment::createForUser($user->getId(), WorkspaceRole::COLLABORATOR))),
                'noRoles' => $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::createEmpty()),
                'otherBase' => (function () use ($crId, $name, $title, $description, $user): void {
                    $this->workspaceService->createSharedWorkspace($crId, WorkspaceName::fromString('some-base'), $title, $description, WorkspaceName::forLive(), WorkspaceRoleAssignments::createEmpty());
                    $this->workspaceService->createSharedWorkspace($crId, $name, $title, $description, WorkspaceName::fromString('some-base'), WorkspaceRoleAssignments::createForPrivateWorkspace($user->getId()));
                })(),
                'personalOfOther' => $this->workspaceService->createPersonalWorkspace($crId, $name, $title, $description, WorkspaceName::forLive(), $other->getId()),
            };
        });
    }

    /**
     * ensureNameFor() as "editor": 409, a warning in the log (name and user id, nothing else).
     */
    private function assertRefused(string $name): void
    {
        $user = $this->user('editor');
        $this->authenticateAs('editor');
        $this->logger->records = [];
        try {
            $this->service->ensureNameFor($user);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $exception) {
            self::assertSame(409, $exception->getStatusCode());
            self::assertSame("Workspace '{$name}' exists but is not the AI workspace of this user. Ask an administrator to remove or rename the workspace '{$name}'.", $exception->getMessage());
        }
        self::assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        self::assertSame('warning', $level);
        self::assertStringContainsString($name, $message);
        self::assertSame($name, $context['workspace'] ?? null);
        self::assertSame($user->getId()->value, $context['userId'] ?? null);
    }

    /**
     * Everything ensureNameFor() could change: content stream (nothing written into it), base, metadata, roles.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $name): array
    {
        $workspace = $this->contentRepository()->findWorkspaceByName(WorkspaceName::fromString($name));
        $metadata = $this->workspaceService->getWorkspaceMetadata($this->contentRepositoryId(), WorkspaceName::fromString($name));
        return [
            'contentStream' => $workspace?->currentContentStreamId->value,
            'base' => $workspace?->baseWorkspaceName?->value,
            'title' => $metadata->title->value,
            'classification' => $metadata->classification->value,
            'owner' => $metadata->ownerUserId?->value,
            'roles' => $this->assignments($name),
        ];
    }

    /**
     * @return list<array{string, string, string}> [content repository, workspace, user id]
     */
    private function records(): array
    {
        $entityManager = $this->objectManager->get(EntityManagerInterface::class);
        $entityManager->clear();
        $result = [];
        foreach ($entityManager->getRepository(AiWorkspaceRecord::class)->findAll() as $record) {
            $result[] = [$record->getContentRepositoryId(), $record->getWorkspaceName(), $record->getUserId()];
        }
        return $result;
    }

    private function recordFor(string $name): ?AiWorkspaceRecord
    {
        $entityManager = $this->objectManager->get(EntityManagerInterface::class);
        $entityManager->clear();
        return $entityManager->getRepository(AiWorkspaceRecord::class)->findOneBy(['contentRepositoryId' => self::CONTENT_REPOSITORY_ID, 'workspaceName' => $name]);
    }

    /**
     * @return array{id: string, sequencenumber: int|string}|null
     */
    private function latestCreationEvent(string $name): ?array
    {
        $row = $this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchAssociative(
            'SELECT id, sequencenumber FROM cr_' . self::CONTENT_REPOSITORY_ID . '_events WHERE stream = ? AND type = ? ORDER BY sequencenumber DESC LIMIT 1',
            ['Workspace:' . $name, 'WorkspaceWasCreated']
        );
        return $row === false ? null : $row;
    }

    /**
     * @return array{string, int}
     */
    private function recordBinding(string $name): array
    {
        $row = $this->recordRow($name);
        return [(string)$row['creationeventid'], (int)$row['creationsequencenumber']];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordRow(string $name): array
    {
        $row = $this->objectManager->get(EntityManagerInterface::class)->getConnection()->fetchAssociative(
            'SELECT * FROM upassist_neos_mcp_aiworkspace WHERE workspacename = ?',
            [$name]
        );
        self::assertIsArray($row, 'record of ' . $name);
        return $row;
    }

    /**
     * A record as AiWorkspaceRecords writes it, bound to the workspace's latest creation event when there is one (so
     * that only the other checks can refuse it).
     */
    private function insertRecord(string $name, string $userId): void
    {
        $event = $this->latestCreationEvent($name);
        $this->objectManager->get(EntityManagerInterface::class)->getConnection()->insert('upassist_neos_mcp_aiworkspace', [
            'persistence_object_identifier' => \Neos\Flow\Utility\Algorithms::generateUUID(),
            'contentrepositoryid' => self::CONTENT_REPOSITORY_ID,
            'workspacename' => $name,
            'userid' => $userId,
            'createdat' => '2020-01-01 00:00:00',
            'creationeventid' => $event['id'] ?? '',
            'creationsequencenumber' => (int)($event['sequencenumber'] ?? 0),
        ]);
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $username, array $roles): void
    {
        // Like UserService::createUser(), without hashing a password (nobody logs in here)
        $policyService = $this->objectManager->get(PolicyService::class);
        $account = new Account();
        $account->setAccountIdentifier($username);
        $account->setAuthenticationProviderName('Neos.Neos:Backend');
        $account->setCredentialsSource('no-password');
        $account->setRoles(array_map(static fn (string $role) => $policyService->getRole($role), $roles));
        $user = new User();
        $user->setName(new PersonName('', ucfirst($username), '', 'Tester'));
        $this->objectManager->get(PartyService::class)->assignAccountToParty($account, $user);
        $this->objectManager->get(PartyRepository::class)->add($user);
        $this->objectManager->get(AccountRepository::class)->add($account);
        $this->persistenceManager->persistAll();
    }

    private function account(string $username): Account
    {
        $account = $this->objectManager->get(AccountRepository::class)->findByAccountIdentifierAndAuthenticationProviderName($username, 'Neos.Neos:Backend');
        self::assertNotNull($account, 'account ' . $username);
        return $account;
    }

    private function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    private function authenticateAs(string $username): void
    {
        $this->objectManager->get(SecurityContext::class)->clearContext();
        $this->authenticateAccount($this->account($username));
        self::assertSame($this->user($username), $this->objectManager->get(UserService::class)->getCurrentUser());
    }

    /**
     * The permissions Neos itself evaluates (Neos UI, Workspaces module, content repository commands) for that user.
     */
    private function assertPermissions(string $username, string $workspaceName, bool $read, bool $write, bool $manage): void
    {
        $this->authenticateAs($username);
        $permissions = $this->objectManager->get(ContentRepositoryAuthorizationService::class)->getWorkspacePermissions(
            $this->contentRepositoryId(),
            WorkspaceName::fromString($workspaceName),
            $this->objectManager->get(SecurityContext::class)->getRoles(),
            $this->user($username)->getId()
        );
        self::assertInstanceOf(WorkspacePermissions::class, $permissions);
        self::assertSame(['read' => $read, 'write' => $write, 'manage' => $manage], ['read' => $permissions->read, 'write' => $permissions->write, 'manage' => $permissions->manage], $username . ': ' . $permissions->getReason());
    }

    /**
     * @return list<array{string, string, string}> [subject type, subject, role]
     */
    private function assignments(string $workspaceName): array
    {
        $result = [];
        foreach ($this->workspaceService->getWorkspaceRoleAssignments($this->contentRepositoryId(), WorkspaceName::fromString($workspaceName)) as $assignment) {
            $result[] = [$assignment->subject->type->name, $assignment->subject->value, $assignment->role->name];
        }
        sort($result);
        return $result;
    }

    private function countWorkspacesNamed(string $name): int
    {
        $count = 0;
        foreach ($this->contentRepository()->findWorkspaces() as $workspace) {
            if ($workspace->workspaceName->value === $name) {
                $count++;
            }
        }
        return $count;
    }
}
