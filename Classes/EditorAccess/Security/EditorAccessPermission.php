<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Security;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Security\Account;
use Neos\Flow\Security\AccountRepository;
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Flow\Security\Policy\PolicyService;

/**
 * Whether a Neos account may use Editor access: the privilege target `UpAssist.Neos.Mcp:EditorAccess` (granted to the
 * role `UpAssist.Neos.Mcp:EditorAccess`), evaluated for the roles of that account only (with their parent roles) and
 * never for whatever else happens to be authenticated in the current security context.
 *
 * Used by the authorize/consent screens, the access-token check on every MCP request and the refresh grant, so they
 * all decide the same.
 *
 * @Flow\Scope("singleton")
 */
class EditorAccessPermission
{
    public const PRIVILEGE_TARGET = 'UpAssist.Neos.Mcp:EditorAccess';

    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var PolicyService
     */
    protected $policyService;

    /**
     * @Flow\Inject
     * @var AccountRepository
     */
    protected $accountRepository;

    public const ACCOUNT_PROVIDER = 'Neos.Neos:Backend';

    /**
     * The active (not expired) Neos backend account with this identifier, if it (still) has Editor access; else null.
     * The one lookup behind every token check: the access token on each MCP request and the refresh grant.
     */
    public function activeAccountWithEditorAccess(string $accountIdentifier): ?Account
    {
        if ($accountIdentifier === '') {
            return null;
        }
        $account = $this->accountRepository->findActiveByAccountIdentifierAndAuthenticationProviderName($accountIdentifier, self::ACCOUNT_PROVIDER);
        return $account instanceof Account && $this->isGrantedTo($account) ? $account : null;
    }

    public function isGrantedTo(Account $account): bool
    {
        return $this->isPrivilegeTargetGrantedTo($account, self::PRIVILEGE_TARGET);
    }

    /**
     * Whether a privilege target is granted to the roles of this account (with parent roles, Everybody and
     * AuthenticatedUser), independent of the current security context.
     */
    public function isPrivilegeTargetGrantedTo(Account $account, string $privilegeTarget): bool
    {
        $roles = [];
        foreach (['Neos.Flow:Everybody', 'Neos.Flow:AuthenticatedUser'] as $systemRole) {
            $roles[$systemRole] = $this->policyService->getRole($systemRole);
        }
        foreach ($account->getRoles() as $role) {
            $roles[$role->getIdentifier()] = $role;
            foreach ($role->getAllParentRoles() as $parentRole) {
                $roles[$parentRole->getIdentifier()] = $parentRole;
            }
        }
        return $this->privilegeManager->isPrivilegeTargetGrantedForRoles(array_values($roles), $privilegeTarget);
    }
}
