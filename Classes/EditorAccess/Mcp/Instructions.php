<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Exception\InvalidLocaleIdentifierException;
use Neos\Flow\I18n\Locale;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Security\Policy\Role;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;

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
     * @var AiWorkspaceService
     */
    protected $aiWorkspaceService;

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
                $this->aiWorkspaceService->workspaceNameFor($context->user),
                $this->aiWorkspaceService->workspaceTitleFor($context->user),
            ],
            null,
            $this->locale($context),
            'EditorAccess',
            'UpAssist.Neos.Mcp'
        ) ?? '';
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
