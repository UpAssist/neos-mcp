<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser('editor', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('admin', ['Neos.Neos:Administrator']);
        $this->service = $this->objectManager->get(AiWorkspaceService::class);
        $this->workspaceService = $this->objectManager->get(WorkspaceService::class);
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

        $this->authenticateAs('editor');
        self::assertSame($name, $this->service->ensureNameFor($user));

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
     * @return array<string, array{string}>
     */
    public static function foreignWorkspaces(): array
    {
        return [
            'another user is manager' => ['otherManager'],
            'the user and a group' => ['userAndGroup'],
            'the user as collaborator' => ['userCollaborator'],
            'no role at all' => ['noRoles'],
            'another base than live' => ['otherBase'],
            'personal workspace of another user' => ['personalOfOther'],
        ];
    }

    /**
     * A workspace of that name that is not exactly the user's AI workspace is never adopted, and stays as it is.
     *
     * @test
     * @dataProvider foreignWorkspaces
     */
    public function testRefusesForeignWorkspaceOfThatName(string $case): void
    {
        $user = $this->user('editor');
        $other = $this->user('other');
        $name = WorkspaceName::fromString($this->service->workspaceNameFor($user));
        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function () use ($case, $name, $user, $other): void {
            $crId = $this->contentRepositoryId();
            $title = WorkspaceTitle::fromString('Foreign');
            $description = WorkspaceDescription::fromString('');
            match ($case) {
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
        $assignmentsBefore = $this->assignments($name->value);

        $this->authenticateAs('editor');
        try {
            $this->service->ensureNameFor($user);
            self::fail('Expected a BridgeException');
        } catch (BridgeException $exception) {
            self::assertSame(409, $exception->getStatusCode());
            self::assertSame("Workspace '{$name->value}' exists but is not the AI workspace of this user.", $exception->getMessage());
        }

        self::assertSame($assignmentsBefore, $this->assignments($name->value));
        self::assertSame('Foreign', $this->workspaceService->getWorkspaceMetadata($this->contentRepositoryId(), $name)->title->value);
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
