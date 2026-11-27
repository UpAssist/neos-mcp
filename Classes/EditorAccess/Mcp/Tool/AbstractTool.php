<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\ToolHandlerInterface;
use Neos\ContentRepository\Domain\Service\ContextFactoryInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\EditorContext;
use UpAssist\Neos\Mcp\Service\AiWorkspaceService;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\NodeLocator;
use UpAssist\Neos\Mcp\Service\InvalidDimensionsException;

/**
 * One MCP tool of Editor access: the PHP counterpart of a tool of the stdio client (same name, description and input
 * schema, see ToolParityTest), working for one editor (EditorContext).
 *
 * - The workspace is always the editor's own AI workspace (AiWorkspaceService::ensureFor), never one from the input:
 *   no schema has a "workspace" property, and the SDK refuses arguments that are not in the schema.
 * - Everything runs with the editor's own Neos account and its node privileges (no authorization checks are skipped).
 * - Failures are tool results with isError (the model sees them), never an HTTP 500 or a JSON-RPC internal error:
 *   a BridgeException or invalid dimensions with their message, a refused Neos privilege with a short explanation,
 *   anything else with a generic message (logged). After a failure the pending changes of the unit of work are
 *   discarded, so a failed call does not get half saved at the end of the request.
 * - Results are compact JSON, at most MAX_RESULT_CHARACTERS (Claude's limit for a tool result is about 150,000
 *   characters): a tool may first make its result smaller (shrink()), otherwise the text is cut with a note.
 * - No tool streams or talks back to the client (no ClientGateway use): every call is one JSON response.
 */
abstract class AbstractTool implements ToolHandlerInterface
{
    public const SCOPE_READ = 'neos:read';
    public const SCOPE_WRITE = 'neos:write';
    public const SCOPE_PUBLISH = 'neos:publish';

    public const MAX_RESULT_CHARACTERS = 150000;

    /**
     * Fixed Editor-access sentences appended to the client's descriptions (spec §5.3).
     */
    public const READS_AI_WORKSPACE = 'Editor access: reads your own private AI workspace (live content plus the changes made there); there is no "workspace" argument.';
    public const WRITES_AI_WORKSPACE = 'Editor access: writes to your own private AI workspace, never to the shared mcp workspace, your personal workspace or live; there is no "workspace" argument. The editor reviews the changes in the Neos backend under Management → Workspaces → "AI – <name>" → Review, where each change can be published or discarded; the editor should not select the AI workspace as their own target workspace (their own publishes would then go into it).';

    /**
     * @Flow\Inject
     * @var AiWorkspaceService
     */
    protected $aiWorkspaceService;

    /**
     * @Flow\Inject
     * @var NodeLocator
     */
    protected $nodeLocator;

    /**
     * @Flow\Inject
     * @var PersistenceManagerInterface
     */
    protected $persistenceManager;

    /**
     * @Flow\Inject
     * @var ContextFactoryInterface
     */
    protected $contextFactory;

    /**
     * @Flow\Inject(name="Neos.Flow:SystemLogger")
     * @var LoggerInterface
     */
    protected $logger;

    public function __construct(protected readonly EditorContext $context)
    {
    }

    abstract public static function name(): string;

    abstract public static function description(): string;

    /**
     * @return array<string, mixed>
     */
    abstract public static function inputSchema(): array;

    /**
     * The scope a tools/call of this tool needs (on top of neos:read, which every request needs).
     */
    public static function requiredScope(): string
    {
        return self::SCOPE_READ;
    }

    public function definition(): Tool
    {
        return new Tool(static::name(), null, static::inputSchema(), static::description(), null);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    final public function execute(array $arguments, ClientGateway $gateway): CallToolResult
    {
        // The SDK's ScopePolicy checks this before the call already; checked again so a tool never runs without it.
        if (!$this->context->hasScope(static::requiredScope())) {
            return self::error(sprintf('This tool needs the scope "%s", which this connection was not granted. Connect again and allow it.', static::requiredScope()));
        }
        try {
            $text = $this->format($this->run(self::plainArguments($arguments)));
        } catch (BridgeException $exception) {
            $this->discardPendingChanges();
            return self::error($exception->getMessage());
        } catch (InvalidDimensionsException $exception) {
            $this->discardPendingChanges();
            return self::error($exception->getMessage());
        } catch (AccessDeniedException $exception) {
            $this->discardPendingChanges();
            $this->logger->info(sprintf('Editor access: tool %s refused by Neos for account %s: %s', static::name(), $this->context->account->getAccountIdentifier(), $exception->getMessage()));
            return self::error('Neos refused this: your Neos account is not allowed to make this change. Nothing was changed.');
        } catch (\Throwable $exception) {
            $this->discardPendingChanges();
            $this->logger->error(sprintf('Editor access: tool %s failed: %s', static::name(), $exception->getMessage()), ['exception' => $exception]);
            return self::error(sprintf('An unexpected error occurred in %s. The details are in the Neos log.', static::name()));
        }
        return CallToolResult::success([new TextContent($text)]);
    }

    /**
     * @param array<string, mixed> $arguments the validated tool arguments
     * @return array<mixed>
     * @throws BridgeException|InvalidDimensionsException
     */
    abstract protected function run(array $arguments): array;

    /**
     * A smaller version of a result that is too large, or null when the tool cannot make it smaller (then the text is
     * cut). Called repeatedly while the result is still too large and the tool returns something new.
     *
     * @param array<mixed> $data
     * @return array<mixed>|null
     */
    protected function shrink(array $data): ?array
    {
        return null;
    }

    /**
     * The editor's AI workspace (created on first use): the only workspace a tool reads from or writes to.
     */
    protected function aiWorkspaceName(): string
    {
        return $this->aiWorkspaceService->ensureFor($this->context->user)->getName();
    }

    /**
     * The "dimensions" argument (an object such as {"language":"nl"}) as dimension => preset, [] when not given.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, string>
     * @throws InvalidDimensionsException
     */
    protected function dimensions(array $arguments, string $key = 'dimensions'): array
    {
        if (!isset($arguments[$key])) {
            return [];
        }
        return $this->nodeLocator->dimensionSelection()->parse($arguments[$key]) ?? [];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected static function string(array $arguments, string $key, string $default = ''): string
    {
        $value = $arguments[$key] ?? $default;
        return is_scalar($value) ? (string)$value : $default;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected static function optionalString(array $arguments, string $key): ?string
    {
        $value = $arguments[$key] ?? null;
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * The SDK hands over nested JSON objects (dimensions, properties, a link value) as stdClass: plain arrays here,
     * as the services and the REST bridge expect them.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private static function plainArguments(array $arguments): array
    {
        return json_decode(json_encode($arguments, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR) ?? [];
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }

    /**
     * A failed call must not be saved halfway: Flow persists the unit of work after the request.
     */
    private function discardPendingChanges(): void
    {
        try {
            $this->persistenceManager->clearState();
            $this->contextFactory->reset();
        } catch (\Throwable $exception) {
            $this->logger->warning('Editor access: could not discard pending changes: ' . $exception->getMessage());
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function format(array $data): string
    {
        $text = self::encode($data);
        while (mb_strlen($text) > self::MAX_RESULT_CHARACTERS && ($smaller = $this->shrink($data)) !== null && $smaller !== $data) {
            $data = $smaller;
            $text = self::encode($data);
        }
        $length = mb_strlen($text);
        if ($length <= self::MAX_RESULT_CHARACTERS) {
            return $text;
        }
        $note = sprintf(
            "\n\n[Result truncated: %%d of %d characters shown, because a tool result may be at most %d characters. "
            . 'The JSON above is incomplete. Ask for less (for example one site, one page, other dimensions or a smaller limit) to see the rest.]',
            $length,
            self::MAX_RESULT_CHARACTERS
        );
        $keep = self::MAX_RESULT_CHARACTERS - mb_strlen(sprintf($note, self::MAX_RESULT_CHARACTERS));
        return mb_substr($text, 0, $keep) . sprintf($note, $keep);
    }

    /**
     * @param array<mixed> $data
     */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
