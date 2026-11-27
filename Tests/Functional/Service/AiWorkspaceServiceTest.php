<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Repository\WorkspaceRepository;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Service\UserService;
use Neos\Party\Domain\Model\PersonName;
use Neos\Party\Domain\Repository\PartyRepository;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\Security\EditorAccessTestCase;

/**
 * The private AI workspace per user: `mcp-<hash>`, base live, owned by the user, separate from the personal workspace.
 */
class AiWorkspaceServiceTest extends EditorAccessTestCase
{
    protected $testableSecurityEnabled = true;

    private AiWorkspaceService $service;
    private WorkspaceRepository $workspaces;

    public function setUp(): void
    {
        parent::setUp();
        $this->createUser('other', ['Neos.Neos:Editor', 'UpAssist.Neos.Mcp:EditorAccess']);
        $this->createUser('admin', ['Neos.Neos:Administrator']);
        $this->service = $this->objectManager->get(AiWorkspaceService::class);
        $this->workspaces = $this->objectManager->get(WorkspaceRepository::class);
        if ($this->workspaces->findByIdentifier('live') === null) {
            $this->workspaces->add(new Workspace('live'));
            $this->persistenceManager->persistAll();
        }
    }

    private function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }

    private function expectedName(User $user): string
    {
        return 'mcp-' . substr(hash('sha256', $this->persistenceManager->getIdentifierByObject($user)), 0, 24);
    }

    /**
     * @test
     */
    public function testCreatesPrivateWorkspaceOnFirstCall(): void
    {
        $user = $this->user('editor');
        $name = $this->expectedName($user);
        self::assertNull($this->workspaces->findByIdentifier($name));

        $workspace = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();

        self::assertSame($name, $workspace->getName());
        self::assertSame($name, $this->service->workspaceNameFor($user));
        self::assertMatchesRegularExpression('/^mcp-[0-9a-f]{24}$/', $name);
        self::assertSame("AI \u{2013} Editor Tester", $workspace->getTitle());
        self::assertSame('live', $workspace->getBaseWorkspace()?->getName());
        self::assertSame($user, $workspace->getOwner());
        self::assertTrue($workspace->isPrivateWorkspace());
        self::assertFalse($workspace->isPersonalWorkspace());
        self::assertSame($workspace, $this->workspaces->findByIdentifier($name));
    }

    /**
     * @test
     */
    public function testIdempotent(): void
    {
        $user = $this->user('editor');
        $first = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();
        $second = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();

        self::assertSame($first, $second);
        self::assertSame(1, $this->countWorkspacesNamed($this->service->workspaceNameFor($user)));
    }

    /**
     * @test
     */
    public function testRecreatedAfterDeletion(): void
    {
        $user = $this->user('editor');
        $first = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();
        $this->workspaces->remove($first);
        $this->persistenceManager->persistAll();
        // Production databases have nodedata.workspace -> workspace(name) ON DELETE SET NULL, so the old root node never
        // clashes with the new one. The SQLite test database does not enforce foreign keys, so do the same by hand.
        $this->objectManager->get(\Doctrine\ORM\EntityManagerInterface::class)->getConnection()
            ->executeStatement('DELETE FROM neos_contentrepository_domain_model_nodedata WHERE workspace = ?', [$this->service->workspaceNameFor($user)]);
        self::assertNull($this->workspaces->findByIdentifier($this->service->workspaceNameFor($user)));

        $second = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();

        self::assertSame($this->service->workspaceNameFor($user), $second->getName());
        self::assertSame($user, $second->getOwner());
        self::assertSame($second, $this->workspaces->findByIdentifier($second->getName()));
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
        $workspace = $this->service->ensureFor($this->user('editor'));
        $this->persistenceManager->persistAll();

        $this->authenticateAccount($this->account('other'));
        $userService = $this->objectManager->get(UserService::class);
        self::assertFalse($userService->currentUserCanReadWorkspace($workspace));
        self::assertFalse($userService->currentUserCanPublishToWorkspace($workspace));

        $this->authenticateAccount($this->account('editor'));
        self::assertTrue($userService->currentUserCanReadWorkspace($workspace));
    }

    /**
     * @test
     */
    public function testAdministratorCannotReadButCanManage(): void
    {
        $workspace = $this->service->ensureFor($this->user('editor'));
        $this->persistenceManager->persistAll();

        $this->authenticateAccount($this->account('admin'));
        $userService = $this->objectManager->get(UserService::class);
        self::assertFalse($userService->currentUserCanReadWorkspace($workspace));
        self::assertTrue($userService->currentUserCanManageWorkspace($workspace));
    }

    /**
     * @test
     */
    public function testNameIsStableWhenUserIsRenamed(): void
    {
        $user = $this->user('editor');
        $before = $this->service->workspaceNameFor($user);
        $workspace = $this->service->ensureFor($user);
        $this->persistenceManager->persistAll();

        $user->setName(new PersonName('', 'Renamed', '', 'Person'));
        $this->objectManager->get(PartyRepository::class)->update($user);
        $this->persistenceManager->persistAll();

        self::assertSame($before, $this->service->workspaceNameFor($user));
        self::assertSame($workspace, $this->service->ensureFor($user));
    }

    /**
     * @test
     */
    public function testRefusesWorkspaceOfThatNameOwnedBySomeoneElse(): void
    {
        $user = $this->user('editor');
        $this->workspaces->add(new Workspace($this->service->workspaceNameFor($user), $this->workspaces->findByIdentifier('live'), $this->user('other')));
        $this->persistenceManager->persistAll();

        $this->expectException(BridgeException::class);
        $this->expectExceptionCode(409);
        $this->service->ensureFor($user);
    }

    /**
     * @test
     */
    public function testRefusesWorkspaceOfThatNameWithoutOwner(): void
    {
        $user = $this->user('editor');
        $this->workspaces->add(new Workspace($this->service->workspaceNameFor($user), $this->workspaces->findByIdentifier('live')));
        $this->persistenceManager->persistAll();

        $this->expectException(BridgeException::class);
        $this->expectExceptionCode(409);
        $this->service->ensureFor($user);
    }

    /**
     * @test
     */
    public function testRefusesWorkspaceOfThatNameWithAnotherBase(): void
    {
        $user = $this->user('editor');
        $base = new Workspace('some-base', $this->workspaces->findByIdentifier('live'));
        $this->workspaces->add($base);
        $this->workspaces->add(new Workspace($this->service->workspaceNameFor($user), $base, $user));
        $this->persistenceManager->persistAll();

        $this->expectException(BridgeException::class);
        $this->expectExceptionCode(409);
        $this->service->ensureFor($user);
    }

    private function countWorkspacesNamed(string $name): int
    {
        $count = 0;
        foreach ($this->workspaces->findAll() as $workspace) {
            if ($workspace->getName() === $name) {
                $count++;
            }
        }
        return $count;
    }
}
