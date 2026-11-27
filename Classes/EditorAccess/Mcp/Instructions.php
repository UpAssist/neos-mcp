<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Exception\InvalidLocaleIdentifierException;
use Neos\Flow\I18n\Locale;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Policy\Role;

/**
 * The `instructions` the MCP server sends with `initialize`: Editor access, for whom (name and roles), the AI workspace
 * the changes go to, how the editor reviews them, and that publishing only happens on explicit request.
 *
 * Language: the Neos backend interface language of the user (as on the consent screen), else Neos' default interface
 * language. Dutch for "nl", English (the XLIFF source) for any other language.
 *
 * @Flow\Scope("singleton")
 */
class Instructions
{
    /**
     * @Flow\Inject
     * @var Translator
     */
    protected $translator;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\InjectConfiguration(path="userInterface.defaultLanguage", package="Neos.Neos")
     * @var string|null
     */
    protected $defaultInterfaceLanguage;

    public function forContext(EditorContext $context): string
    {
        $name = trim((string)$context->user->getName()?->getFullName());
        $roles = array_map(static function (Role $role): string {
            $label = trim((string)$role->getLabel());
            return $label !== '' ? $label : $role->getIdentifier();
        }, array_values($context->account->getRoles()));

        return $this->translator->translateById(
            'mcp.instructions',
            [
                $name !== '' ? $name : $context->account->getAccountIdentifier(),
                implode(', ', $roles),
                $this->workspaceName($context),
            ],
            null,
            $this->locale($context),
            'EditorAccess',
            'UpAssist.Neos.Mcp'
        ) ?? '';
    }

    /**
     * The name of the user's private AI workspace, stable across renames: `mcp-` and 24 hex characters of the hash of
     * the user's persistence identifier (valid as a Neos 9 WorkspaceName too).
     */
    public function workspaceName(EditorContext $context): string
    {
        return 'mcp-' . substr(hash('sha256', (string)$this->persistenceManager->getIdentifierByObject($context->user)), 0, 24);
    }

    private function locale(EditorContext $context): Locale
    {
        $language = $context->user->getPreferences()->getInterfaceLanguage();
        $language = is_string($language) && $language !== '' ? $language : ($this->defaultInterfaceLanguage ?: 'nl');
        try {
            return new Locale($language);
        } catch (InvalidLocaleIdentifierException) {
            return new Locale('nl');
        }
    }
}
