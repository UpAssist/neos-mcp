<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Controller\Module;

use Neos\Error\Messages\Message;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\Domain\Model\User;
use Neos\Party\Domain\Service\PartyService;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataResolver;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Domain\AccessTokenRecord;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Repository\AccessTokenRepository;
use UpAssist\Neos\Mcp\EditorAccess\Security\EditorAccessPermission;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;

/**
 * Backend module "AI-assistent" (management/aiassistant) of Editor access.
 *
 * Editors with the role UpAssist.Neos.Mcp:EditorAccess see the connector URL with instructions and their own
 * connections, and can revoke them. Administrators additionally see and revoke the connections of all users; an
 * administrator without the role sees only the link to that overview (they cannot connect themselves).
 *
 * Access: the module privilege `UpAssist.Neos.Mcp:Module.AiAssistant` covers every action of this controller, so the
 * administrator-only actions check their own privilege target (`UpAssist.Neos.Mcp:AiAssistantAdmin`) explicitly.
 *
 * The account of a revoke always comes from the security context. Only adminRevokeAction takes an account from the
 * request, and only for administrators.
 *
 * @Flow\Scope("singleton")
 */
class AiAssistantController extends AbstractModuleController
{
    public const ADMIN_PRIVILEGE_TARGET = 'UpAssist.Neos.Mcp:AiAssistantAdmin';
    private const BACKEND_PROVIDER = 'Neos.Neos:Backend';

    /**
     * @Flow\Inject
     * @var EditorAccessConfiguration
     */
    protected $configuration;

    /**
     * @Flow\Inject
     * @var AccessTokenRepository
     */
    protected $accessTokens;

    /**
     * @Flow\Inject
     * @var ClientMetadataResolver
     */
    protected $clientMetadata;

    /**
     * @Flow\Inject
     * @var SecurityContext
     */
    protected $securityContext;

    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var PartyService
     */
    protected $partyService;

    /**
     * @Flow\Inject
     * @var AccountRepository
     */
    protected $accountRepository;

    /**
     * @Flow\Inject
     * @var EditorAccessPermission
     */
    protected $editorAccessPermission;

    /**
     * @Flow\Inject
     * @var AiWorkspaceService
     */
    protected $aiWorkspaceService;

    /**
     * @Flow\Inject
     * @var Translator
     */
    protected $translator;

    /**
     * The connector URL with instructions, and the connections of the current user.
     */
    public function indexAction(): void
    {
        $hasEditorAccess = $this->hasEditorAccess();
        $this->view->assignMultiple([
            'status' => $this->status(),
            'connectorUrl' => $this->configuration->resourceUrl(),
            // administrators without the role EditorAccess cannot connect: no connect section, no own connections
            'hasEditorAccess' => $hasEditorAccess,
            'connections' => $hasEditorAccess ? $this->connections($this->ownAccountIdentifier()) : [],
            'isAdministrator' => $this->isAdministrator(),
            'aiWorkspaceTitle' => $this->aiWorkspaceTitle(),
        ]);
    }

    /**
     * Revokes the connection of the current user with one client (all its access and refresh tokens).
     */
    public function revokeAction(string $clientId): void
    {
        $this->requirePost();
        $this->accessTokens->revokeForAccountAndClient($this->ownAccountIdentifier(), $clientId);
        $this->addFlashMessage($this->label('module.flash.revoked'), '', Message::SEVERITY_OK);
        $this->redirect('index');
    }

    /**
     * Administrators: the connections of all users.
     */
    public function adminAction(): void
    {
        $this->requireAdministrator();
        $accounts = [];
        foreach ($this->accessTokens->findActiveGroupedByClient(null) as $records) {
            foreach ($records as $record) {
                $accounts[$record->getAccountIdentifier()][] = $record;
            }
        }
        ksort($accounts);
        $users = [];
        foreach ($accounts as $accountIdentifier => $records) {
            $users[] = [
                'accountIdentifier' => $accountIdentifier,
                'name' => $this->userName($accountIdentifier),
                'connections' => $this->groupByClient($records),
            ];
        }
        $this->view->assign('users', $users);
    }

    /**
     * Administrators: revokes the connection of any user with one client.
     */
    public function adminRevokeAction(string $accountIdentifier, string $clientId): void
    {
        $this->requireAdministrator();
        $this->requirePost();
        $this->accessTokens->revokeForAccountAndClient($accountIdentifier, $clientId);
        $this->addFlashMessage($this->label('module.flash.revoked'), '', Message::SEVERITY_OK);
        $this->redirect('admin');
    }

    /**
     * 'ready', 'disabled' (Editor access is switched off) or 'misconfigured': no URL is shown unless it is ready.
     */
    private function status(): string
    {
        if (!$this->configuration->isEnabled()) {
            return 'disabled';
        }
        try {
            $this->configuration->assertReady();
        } catch (EditorAccessMisconfigured) {
            return 'misconfigured';
        }
        return 'ready';
    }

    private function ownAccountIdentifier(): string
    {
        $account = $this->securityContext->getAccountByAuthenticationProviderName(self::BACKEND_PROVIDER);
        if (!$account instanceof Account) {
            throw new AccessDeniedException('No Neos backend account', 1764250001);
        }
        return $account->getAccountIdentifier();
    }

    /**
     * The same decision as the authorize screen: the privilege target EditorAccess for the roles of the backend account.
     */
    private function hasEditorAccess(): bool
    {
        $account = $this->securityContext->getAccountByAuthenticationProviderName(self::BACKEND_PROVIDER);
        return $account instanceof Account && $this->editorAccessPermission->isGrantedTo($account);
    }

    /**
     * The title the Workspaces module lists the user's AI workspace under (also before it exists).
     */
    private function aiWorkspaceTitle(): string
    {
        $account = $this->securityContext->getAccountByAuthenticationProviderName(self::BACKEND_PROVIDER);
        $user = $account instanceof Account ? $this->partyService->getAssignedPartyOfAccount($account) : null;
        return $user instanceof User ? $this->aiWorkspaceService->workspaceTitleFor($user) : 'AI';
    }

    private function isAdministrator(): bool
    {
        return $this->privilegeManager->isPrivilegeTargetGranted(self::ADMIN_PRIVILEGE_TARGET);
    }

    private function requireAdministrator(): void
    {
        if (!$this->isAdministrator()) {
            throw new AccessDeniedException('Only administrators may manage the connections of other users', 1764250002);
        }
    }

    /**
     * Revoking changes state: never on a GET (a link or an image would do), where Flow does not check the CSRF token.
     */
    private function requirePost(): void
    {
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            $this->throwStatus(405, null, '');
        }
    }

    /**
     * @return list<array{clientId: string, clientName: string, host: string, since: ?\DateTimeImmutable, lastUsed: ?\DateTimeImmutable}>
     */
    private function connections(string $accountIdentifier): array
    {
        $records = [];
        foreach ($this->accessTokens->findActiveGroupedByClient($accountIdentifier) as $clientRecords) {
            array_push($records, ...$clientRecords);
        }
        return $this->groupByClient($records);
    }

    /**
     * @param list<AccessTokenRecord> $records
     * @return list<array{clientId: string, clientName: string, host: string, since: ?\DateTimeImmutable, lastUsed: ?\DateTimeImmutable}>
     */
    private function groupByClient(array $records): array
    {
        $byClient = [];
        foreach ($records as $record) {
            $clientId = $record->getClientId();
            $since = $record->getGrantedAt();
            $lastUsed = $record->getLastUsedAt();
            $entry = $byClient[$clientId] ?? ['since' => null, 'lastUsed' => null];
            if ($since !== null && ($entry['since'] === null || $since < $entry['since'])) {
                $entry['since'] = $since;
            }
            if ($lastUsed !== null && ($entry['lastUsed'] === null || $lastUsed > $entry['lastUsed'])) {
                $entry['lastUsed'] = $lastUsed;
            }
            $byClient[$clientId] = $entry;
        }
        $connections = [];
        foreach ($byClient as $clientId => $entry) {
            $host = (string)(parse_url($clientId, PHP_URL_HOST) ?: $clientId);
            $connections[] = [
                'clientId' => $clientId,
                // from the cache of validated metadata documents; the host when it is not there (never fetched here)
                'clientName' => $this->clientMetadata->cachedClientName($clientId) ?? $host,
                'host' => $host,
                'since' => $entry['since'],
                'lastUsed' => $entry['lastUsed'],
            ];
        }
        usort($connections, static fn (array $a, array $b) => strcmp($a['clientName'], $b['clientName']));
        return $connections;
    }

    private function userName(string $accountIdentifier): string
    {
        $account = $this->accountRepository->findActiveByAccountIdentifierAndAuthenticationProviderName($accountIdentifier, self::BACKEND_PROVIDER);
        $user = $account instanceof Account ? $this->partyService->getAssignedPartyOfAccount($account) : null;
        $name = $user instanceof User ? trim((string)$user->getName()->getFullName()) : '';
        return $name !== '' ? $name : $accountIdentifier;
    }

    private function label(string $id): string
    {
        return (string)$this->translator->translateById($id, [], null, null, 'EditorAccess', 'UpAssist.Neos.Mcp');
    }
}
