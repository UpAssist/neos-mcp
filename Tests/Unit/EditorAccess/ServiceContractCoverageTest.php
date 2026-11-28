<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess;

use Neos\Flow\Tests\UnitTestCase;
use UpAssist\Neos\Mcp\Build\ServiceContract;

require_once __DIR__ . '/../../../Build/ServiceContract.php';

/**
 * Build/ServiceContract.php pins the services Classes/EditorAccess calls, but only the methods listed in METHODS. This
 * test scans Classes/EditorAccess for every call on a class under UpAssist\Neos\Mcp\Service and fails when a called
 * method (or a read constant) is missing from the contract, so a new call cannot slip past ServiceContractTest.
 *
 * It sees (tokens, not text, so comments and strings do not count):
 * - $this->property->method(...), for a property whose @var or declared type is a service class, also a property
 *   declared in a parent class (properties are collected over all of Classes/EditorAccess);
 * - calls chained on the result, ->other(...), as far as the return types (reflection) are service classes;
 * - Service::method(...), Service::CONSTANT and new Service(...) (__construct).
 * Not seen: a service held in a local variable or passed as an argument. Keep calls on $this->property.
 */
class ServiceContractCoverageTest extends UnitTestCase
{
    private const SERVICE_NAMESPACE = 'UpAssist\\Neos\\Mcp\\Service\\';
    private const EDITOR_ACCESS = __DIR__ . '/../../../Classes/EditorAccess';

    public function testEveryServiceCallOfEditorAccessIsInTheContract(): void
    {
        $calls = $this->scan();

        $missing = [];
        foreach ($calls as $key => $where) {
            [$class, $member] = explode('::', $key, 2);
            $relative = substr($class, strlen(self::SERVICE_NAMESPACE));
            $listed = preg_match('/^[A-Z][A-Z0-9_]*$/', $member) === 1
                ? in_array($member, ServiceContract::CONSTANTS[$relative] ?? [], true)
                : in_array($member, ServiceContract::METHODS[$relative] ?? [], true);
            if (!$listed) {
                $missing[] = $relative . '::' . $member . ' (' . implode(', ', array_unique($where)) . ')';
            }
        }
        self::assertSame([], $missing, 'Add these to Build/ServiceContract.php (METHODS or CONSTANTS) and run Build/export-service-contract.php on both lines');
    }

    /**
     * Guards against a scan that silently finds nothing (a broken pattern would make the test above always pass).
     */
    public function testScanFindsKnownCalls(): void
    {
        $calls = $this->scan();
        foreach ([
            'Content\\ContentWriteService::createContentNode', // $this->contentWriteService->...
            'AiWorkspaceService::ensureNameFor', // property declared in AbstractTool
            'Content\\NodeLocator::dimensionSelection',
            'DimensionSelection::parse', // chained on the return value of dimensionSelection()
            'Content\\UploadSource::fromBase64', // static
            'Content\\UploadSource::MAX_URL_BYTES', // constant
            'BridgeException::__construct', // new
        ] as $expected) {
            self::assertArrayHasKey(self::SERVICE_NAMESPACE . $expected, $calls, implode("\n", array_keys($calls)));
        }
    }

    /**
     * @return array<string, list<string>> "Fully\Qualified\Class::member" => the files that use it
     */
    private function scan(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::EDITOR_ACCESS, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);
        self::assertNotEmpty($files);

        // property name => service class, over all files (inherited properties are used in subclasses)
        $properties = [];
        $parsed = [];
        foreach ($files as $path) {
            $source = (string)file_get_contents($path);
            $tokens = array_values(array_filter(
                \PhpToken::tokenize($source),
                static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])
            ));
            $imports = self::imports($tokens);
            $namespace = self::namespaceOf($tokens);
            $parsed[$path] = [$tokens, $imports, $namespace];

            foreach (self::propertyTypes($source) as $property => $type) {
                $class = self::resolve($type, $imports, $namespace);
                if (!str_starts_with($class, self::SERVICE_NAMESPACE)) {
                    continue;
                }
                self::assertTrue(
                    !isset($properties[$property]) || $properties[$property] === $class,
                    sprintf('Property $%s is a different service class in two places (%s, %s): the scan cannot tell them apart', $property, $properties[$property] ?? '', $class)
                );
                $properties[$property] = $class;
            }
        }
        self::assertNotEmpty($properties, 'no service properties found');

        $calls = [];
        $record = static function (string $class, string $member, string $path) use (&$calls): void {
            $calls[$class . '::' . $member][] = basename($path);
        };
        foreach ($parsed as $path => [$tokens, $imports, $namespace]) {
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                // $this->property->method(
                if ($token->is(T_VARIABLE) && $token->text === '$this'
                    && self::isArrow($tokens[$i + 1] ?? null) && ($tokens[$i + 2] ?? null)?->is(T_STRING)
                    && isset($properties[$tokens[$i + 2]->text])
                    && self::isArrow($tokens[$i + 3] ?? null)
                ) {
                    $class = $properties[$tokens[$i + 2]->text];
                    $j = $i + 4;
                    while ($class !== null && ($tokens[$j] ?? null)?->is(T_STRING) && ($tokens[$j + 1] ?? null)?->text === '(') {
                        $method = $tokens[$j]->text;
                        $record($class, $method, $path);
                        $j = self::afterParentheses($tokens, $j + 1);
                        $class = self::isArrow($tokens[$j] ?? null) ? self::serviceReturnType($class, $method) : null;
                        $j++;
                    }
                    continue;
                }
                // new Service(
                if ($token->is(T_NEW) && ($tokens[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $class = self::resolve($tokens[$i + 1]->text, $imports, $namespace);
                    if (str_starts_with($class, self::SERVICE_NAMESPACE)) {
                        $record($class, '__construct', $path);
                    }
                    continue;
                }
                // Service::method( and Service::CONSTANT
                if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                    && ($tokens[$i + 1] ?? null)?->is(T_DOUBLE_COLON)
                    && ($tokens[$i + 2] ?? null)?->is(T_STRING)
                ) {
                    $class = self::resolve($token->text, $imports, $namespace);
                    $member = $tokens[$i + 2]->text;
                    if (str_starts_with($class, self::SERVICE_NAMESPACE) && $member !== 'class') {
                        $record($class, $member, $path);
                    }
                }
            }
        }
        ksort($calls);
        return $calls;
    }

    /**
     * Properties (also promoted constructor parameters) and their class: the declared type, else the @var of the doc
     * comment right before the declaration.
     *
     * @return array<string, string> property name => type as written
     */
    private static function propertyTypes(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT])
        ));
        $types = [];
        $docComment = null;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_DOC_COMMENT)) {
                $docComment = $token->text;
                continue;
            }
            if (!$token->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR])) {
                if (!$token->is([T_READONLY, T_STATIC, T_ATTRIBUTE]) && $token->text !== ']') {
                    $docComment = null;
                }
                continue;
            }
            $j = $i + 1;
            while (($tokens[$j] ?? null)?->is([T_READONLY, T_STATIC, T_PUBLIC, T_PROTECTED, T_PRIVATE])) {
                $j++;
            }
            $declared = null;
            if (($tokens[$j] ?? null)?->text === '?') {
                $j++;
            }
            if (($tokens[$j] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $declared = $tokens[$j]->text;
                $j++;
            }
            if (!($tokens[$j] ?? null)?->is(T_VARIABLE)) {
                $docComment = null;
                continue; // a method, a constant, a union type: not a service property
            }
            $type = $declared;
            if ($type === null && $docComment !== null && preg_match('/@var\s+\??(\\\\?[A-Za-z_][\w\\\\]*)/', $docComment, $match) === 1) {
                $type = $match[1];
            }
            if ($type !== null) {
                $types[substr($tokens[$j]->text, 1)] = $type;
            }
            $docComment = null;
            $i = $j;
        }
        return $types;
    }

    private static function isArrow(?\PhpToken $token): bool
    {
        return $token !== null && $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]);
    }

    /**
     * @param list<\PhpToken> $tokens
     * @return int the index after the parenthesis that closes the one at $open
     */
    private static function afterParentheses(array $tokens, int $open): int
    {
        $depth = 0;
        $count = count($tokens);
        for ($k = $open; $k < $count; $k++) {
            if ($tokens[$k]->text === '(') {
                $depth++;
            } elseif ($tokens[$k]->text === ')') {
                $depth--;
                if ($depth === 0) {
                    return $k + 1;
                }
            }
        }
        return $count;
    }

    private static function serviceReturnType(string $class, string $method): ?string
    {
        if (!method_exists($class, $method)) {
            return null;
        }
        $type = (new \ReflectionMethod($class, $method))->getReturnType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }
        $name = $type->getName() === 'self' || $type->getName() === 'static' ? $class : $type->getName();
        return str_starts_with($name, self::SERVICE_NAMESPACE) ? $name : null;
    }

    /**
     * @param list<\PhpToken> $tokens
     * @return array<string, string> alias => fully qualified name (top-level use statements only)
     */
    private static function imports(array $tokens): array
    {
        $imports = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '{') {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
            }
            if ($depth !== 0 || !$tokens[$i]->is(T_USE)) {
                continue;
            }
            $name = $tokens[$i + 1] ?? null;
            if ($name === null || !$name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue; // use function / use const
            }
            $fullName = ltrim($name->text, '\\');
            $alias = substr($fullName, (int)strrpos('\\' . $fullName, '\\'));
            if (($tokens[$i + 2] ?? null)?->is(T_AS)) {
                $alias = $tokens[$i + 3]->text;
            }
            $imports[$alias] = $fullName;
        }
        return $imports;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function namespaceOf(array $tokens): string
    {
        foreach ($tokens as $i => $token) {
            if ($token->is(T_NAMESPACE)) {
                return $tokens[$i + 1]->text;
            }
        }
        return '';
    }

    /**
     * @param array<string, string> $imports
     */
    private static function resolve(string $name, array $imports, string $namespace): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name, 2);
        if (isset($imports[$first[0]])) {
            return $imports[$first[0]] . (isset($first[1]) ? '\\' . $first[1] : '');
        }
        return $namespace !== '' ? $namespace . '\\' . $name : $name;
    }
}
