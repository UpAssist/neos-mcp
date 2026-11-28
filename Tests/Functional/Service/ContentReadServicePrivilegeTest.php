<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\Feature\Security\Exception\AccessDenied;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Flow\Security\Policy\PolicyService;
use Neos\Neos\Domain\Model\User;
use Neos\Neos\Domain\Model\WorkspaceDescription;
use Neos\Neos\Domain\Model\WorkspaceTitle;
use Neos\Neos\Domain\Service\WorkspaceService;
use Neos\Party\Domain\Model\PersonName;
use Neos\Party\Domain\Repository\PartyRepository;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\ContentReadService;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Tests\Functional\Support\ContentRepositoryTestCase;

/**
 * Carried from Task 4: the read operations of Editor access with a restricted user. Neos 9's read privileges apply:
 * a node hidden by a ReadNodePrivilege (Testing Policy: subtree tag "secret", only Neos.Neos:Editor may read it) and the
 * workspace of another user can neither be read through getPageContent() / getDocumentProperties() nor resolved
 * through NodeLocator::locate(). A refused workspace is Flow's AccessDeniedException on the contract methods (the
 * tools answer it with their privilege message); the REST bridge (…InSite) lets the content repository's AccessDenied
 * through as before.
 */
class ContentReadServicePrivilegeTest extends ContentRepositoryTestCase
{
    private const SECRET_ID = 'mcp-test-secret';

    protected $testableSecurityEnabled = true;

    private ContentReadService $reader;

    private NodeLocator $locator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = $this->objectManager->get(ContentReadService::class);
        $this->locator = $this->objectManager->get(NodeLocator::class);
        $this->createUser('editor', ['Neos.Neos:Editor']);
        $this->createUser('restricted', ['Neos.Neos:RestrictedEditor']);

        $this->objectManager->get(SecurityContext::class)->withoutAuthorizationChecks(function (): void {
            $origin = OriginDimensionSpacePoint::fromArray(self::DEFAULT_DIMENSIONS);
            $this->contentRepository()->handle(
                CreateNodeAggregateWithNode::create(
                    WorkspaceName::forLive(),
                    NodeAggregateId::fromString(self::SECRET_ID),
                    NodeTypeName::fromString(self::PAGE_TYPE),
                    $origin,
                    NodeAggregateId::fromString(self::SITE_ID),
                    null,
                    PropertyValuesToWrite::fromArray(['title' => 'Secret', 'uriPathSegment' => 'secret'])
                )->withNodeName(NodeName::fromString('secret'))
            );
            $this->contentRepository()->handle(TagSubtree::create(
                WorkspaceName::forLive(),
                NodeAggregateId::fromString(self::SECRET_ID),
                $origin->toDimensionSpacePoint(),
                NodeVariantSelectionStrategy::STRATEGY_ALL_SPECIALIZATIONS,
                SubtreeTag::fromString('secret')
            ));
            $this->objectManager->get(WorkspaceService::class)->createPersonalWorkspace(
                $this->contentRepositoryId(),
                WorkspaceName::fromString('user-editor'),
                WorkspaceTitle::fromString('user-editor'),
                WorkspaceDescription::createEmpty(),
                WorkspaceName::forLive(),
                $this->user('editor')->getId()
            );
        });
        $this->persistenceManager->persistAll();
        $this->resetContentRuntimeState();
    }

    /**
     * @test
     */
    public function aNodeHiddenByAReadPrivilegeCannotBeReadOrLocated(): void
    {
        $this->authenticateAccount($this->account('restricted'));

        foreach ([self::SECRET_ID, '/sites/test-site/secret', '/test-site/secret@live'] as $reference) {
            $this->assertNotFound(fn () => $this->reader->getPageContent('live', $reference, []), 'getPageContent ' . $reference);
            $this->assertNotFound(fn () => $this->reader->getDocumentProperties('live', $reference, []), 'getDocumentProperties ' . $reference);
        }
        self::assertSame(['site' => 'test-site', 'nodeAggregateId' => 'secret'], $this->locator->locate('live', '/sites/test-site/secret'), 'the path does not resolve to the hidden node');
        self::assertNull($this->locator->locate('live', self::SECRET_ID)['site'], 'nothing is told about the hidden node');
        self::assertNotContains('Secret', array_column($this->reader->listPages('live', 'test-site', [])['pages'], 'title'));

        // an editor (Neos.Neos:Editor) may read it
        $this->authenticateAccount($this->account('editor'));
        self::assertSame('Secret', $this->reader->getDocumentProperties('live', '/sites/test-site/secret', [])['title']);
        self::assertSame(['site' => 'test-site', 'nodeAggregateId' => self::SECRET_ID], $this->locator->locate('live', '/sites/test-site/secret'));
    }

    /**
     * @test
     */
    public function theWorkspaceOfAnotherUserCannotBeReadOrLocated(): void
    {
        $this->authenticateAccount($this->account('restricted'));

        foreach ([self::ABOUT_ID, '/sites/test-site/about'] as $reference) {
            $this->assertAccessDenied(fn () => $this->reader->getPageContent('user-editor', $reference, []), 'getPageContent ' . $reference);
            $this->assertAccessDenied(fn () => $this->reader->getDocumentProperties('user-editor', $reference, []), 'getDocumentProperties ' . $reference);
        }
        self::assertSame(['site' => 'test-site', 'nodeAggregateId' => 'about'], $this->locator->locate('user-editor', '/sites/test-site/about'), 'no node of the workspace is resolved');
        self::assertNull($this->locator->locate('user-editor', self::ABOUT_ID)['site']);

        // the REST bridge keeps its behaviour: the content repository's exception
        try {
            $this->reader->getDocumentPropertiesInSite(null, 'user-editor', self::ABOUT_ID, []);
            self::fail('Expected AccessDenied');
        } catch (AccessDenied $exception) {
            self::assertStringContainsString('user-editor', $exception->getMessage());
        }

        // its owner may read it
        $this->authenticateAccount($this->account('editor'));
        self::assertSame('About', $this->reader->getDocumentProperties('user-editor', '/sites/test-site/about', [])['title']);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function assertNotFound(\Closure $call, string $case): void
    {
        try {
            $call();
            self::fail('Expected a 404: ' . $case);
        } catch (BridgeException $exception) {
            self::assertSame(404, $exception->getStatusCode(), $case . ': ' . $exception->getMessage());
            self::assertStringNotContainsString('Secret', $exception->getMessage());
        }
    }

    private function assertAccessDenied(\Closure $call, string $case): void
    {
        try {
            $call();
            self::fail('Expected an AccessDeniedException: ' . $case);
        } catch (AccessDeniedException $exception) {
            self::assertInstanceOf(AccessDenied::class, $exception->getPrevious(), $case);
        }
    }

    /**
     * @param list<string> $roles
     */
    private function createUser(string $username, array $roles): void
    {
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
        self::assertInstanceOf(Account::class, $account);
        return $account;
    }

    private function user(string $username): User
    {
        $user = $this->objectManager->get(PartyService::class)->getAssignedPartyOfAccount($this->account($username));
        self::assertInstanceOf(User::class, $user);
        return $user;
    }
}
