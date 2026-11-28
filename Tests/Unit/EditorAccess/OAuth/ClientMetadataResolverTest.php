<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\OAuth;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Neos\Cache\Frontend\VariableFrontend;
use Neos\Flow\Tests\UnitTestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use UpAssist\Neos\Mcp\EditorAccess\EditorAccessConfiguration;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataResolver;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\Entity\ClientEntity;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\RedirectUriPolicy;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\UnknownClient;

class ClientMetadataResolverTest extends UnitTestCase
{
    private const CLIENT_ID = 'https://claude.ai/oauth/claude-code-client-metadata';

    /** @var list<RequestInterface> */
    private array $requests = [];
    private array $cacheData = [];

    private function document(array $override = []): array
    {
        return array_replace([
            'client_id' => self::CLIENT_ID,
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
        ], $override);
    }

    private function jsonResponse(array|string $body, int $status = 200, string $contentType = 'application/json'): ResponseInterface
    {
        return new Response($status, ['Content-Type' => $contentType], is_string($body) ? $body : json_encode($body));
    }

    private function resolver(ResponseInterface|\Throwable $response, array $settings = []): ClientMetadataResolver
    {
        $http = new class($response, $this->requests) implements ClientInterface {
            public function __construct(private ResponseInterface|\Throwable $response, private array &$requests)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                if ($this->response instanceof \Throwable) {
                    throw $this->response;
                }
                // a fresh body each time so that a second fetch would also work
                return $this->response->withBody(\GuzzleHttp\Psr7\Utils::streamFor((string)$this->response->getBody()));
            }
        };

        $cache = $this->getMockBuilder(VariableFrontend::class)->disableOriginalConstructor()->getMock();
        $cache->method('has')->willReturnCallback(fn ($k) => array_key_exists($k, $this->cacheData));
        $cache->method('get')->willReturnCallback(fn ($k) => $this->cacheData[$k] ?? false);
        $cache->method('set')->willReturnCallback(function ($k, $v) {
            $this->cacheData[$k] = $v;
        });

        $configuration = EditorAccessConfiguration::fromSettings(['oauth' => $settings]);
        $resolver = new ClientMetadataResolver($configuration, new RedirectUriPolicy($configuration));
        $resolver->setHttpClient($http);
        $resolver->setRequestFactory(new HttpFactory());
        $resolver->setCache($cache);
        return $resolver;
    }

    public function testResolvesValidDocument(): void
    {
        $client = $this->resolver($this->jsonResponse($this->document()))->resolve(self::CLIENT_ID);

        self::assertInstanceOf(ClientEntity::class, $client);
        self::assertSame(self::CLIENT_ID, $client->getIdentifier());
        self::assertSame('Claude Code', $client->getName());
        self::assertSame(['http://localhost/callback', 'http://127.0.0.1/callback'], $client->getRedirectUri());
        self::assertFalse($client->isConfidential());
        self::assertCount(1, $this->requests);
        self::assertSame('GET', $this->requests[0]->getMethod());
        self::assertSame(self::CLIENT_ID, (string)$this->requests[0]->getUri());
    }

    public function testFallsBackToHostWhenNameMissing(): void
    {
        $doc = $this->document();
        unset($doc['client_name']);
        self::assertSame('claude.ai', $this->resolver($this->jsonResponse($doc))->resolve(self::CLIENT_ID)->getName());
    }

    public function testRejectsHostNotOnAllowlist(): void
    {
        $resolver = $this->resolver($this->jsonResponse($this->document(['client_id' => 'https://evil.example/c'])));
        $this->expectException(UnknownClient::class);
        try {
            $resolver->resolve('https://evil.example/c');
        } finally {
            self::assertSame([], $this->requests, 'must not fetch from a host that is not allowed');
        }
    }

    public static function lookalikeClientIds(): array
    {
        return [
            'suffix' => ['https://claude.ai.evil.com/x'],
            'prefix' => ['https://evilclaude.ai/x'],
            'userinfo' => ['https://claude.ai@evil.com/x'],
            'userinfo claude' => ['https://evil.com@claude.ai/x'],
            'port' => ['https://claude.ai:8443/x'],
            'no path' => ['https://claude.ai'],
            'fragment' => ['https://claude.ai/x#y'],
            'empty' => [''],
            'not a url' => ['claude'],
        ];
    }

    /**
     * @dataProvider lookalikeClientIds
     */
    public function testRejectsUnsafeClientIds(string $clientId): void
    {
        $resolver = $this->resolver($this->jsonResponse($this->document(['client_id' => $clientId])));
        try {
            $resolver->resolve($clientId);
            self::fail('Expected UnknownClient');
        } catch (UnknownClient) {
            self::assertSame([], $this->requests);
        }
    }

    public function testRejectsHttpClientId(): void
    {
        try {
            $this->resolver($this->jsonResponse($this->document()))->resolve('http://claude.ai/oauth/claude-code-client-metadata');
            self::fail('Expected UnknownClient');
        } catch (UnknownClient) {
            self::assertSame([], $this->requests);
        }
    }

    public function testRejectsMismatchingClientIdInDocument(): void
    {
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse($this->document(['client_id'  => 'https://claude.ai/other'])))->resolve(self::CLIENT_ID);
    }

    public function testDropsRedirectUrisThisSiteDoesNotAllow(): void
    {
        $client = $this->resolver($this->jsonResponse($this->document([
            'redirect_uris' => ['https://evil.example/cb', 'http://localhost/callback', 42],
        ])))->resolve(self::CLIENT_ID);

        self::assertSame(['http://localhost/callback'], $client->getRedirectUri());
        // the cache holds only the kept entry as well
        self::assertSame(['http://localhost/callback'], array_values($this->cacheData)[0]['redirect_uris']);
    }

    public function testRejectsDocumentWithOnlyDisallowedRedirectUris(): void
    {
        $resolver = $this->resolver($this->jsonResponse($this->document([
            'redirect_uris' => ['https://evil.example/cb', 'https://claude.com/api/mcp/auth_callback'],
        ])));
        $this->expectException(UnknownClient::class);
        $resolver->resolve(self::CLIENT_ID);
    }

    public function testRejectionIsLoggedWithHostAndReason(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string)$level, (string)$message];
            }
        };
        $resolver = $this->resolver(new \UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataFetchFailed('Could not fetch claude.ai (curl error 28)'));
        $resolver->setLogger($logger);

        try {
            $resolver->resolve(self::CLIENT_ID);
            self::fail('Expected UnknownClient');
        } catch (UnknownClient) {
        }

        self::assertCount(1, $logger->records);
        [$level, $message] = $logger->records[0];
        self::assertSame('warning', $level);
        self::assertStringContainsString('client_id host claude.ai', $message);
        self::assertStringContainsString('Could not fetch the client metadata document', $message);
        self::assertStringContainsString('curl error 28', $message);
    }

    public function testRejectedClientIdIsLoggedWithoutTheFullValue(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string)$message;
            }
        };
        $resolver = $this->resolver($this->jsonResponse($this->document()));
        $resolver->setLogger($logger);

        try {
            $resolver->resolve('https://evil.example/oauth/metadata?secret=1');
            self::fail('Expected UnknownClient');
        } catch (UnknownClient) {
        }

        self::assertCount(1, $logger->messages);
        self::assertStringContainsString('client_id host evil.example', $logger->messages[0]);
        self::assertStringNotContainsString('secret', $logger->messages[0]);
    }

    public function testRejectsMissingOrEmptyRedirectUris(): void
    {
        foreach ([[], 'x', null] as $value) {
            $this->cacheData = [];
            try {
                $this->resolver($this->jsonResponse($this->document(['redirect_uris' => $value])))->resolve(self::CLIENT_ID);
                self::fail('Expected UnknownClient');
            } catch (UnknownClient) {
                self::assertTrue(true);
            }
        }
    }

    public function testRejectsOversizedDocument(): void
    {
        $body = json_encode($this->document(['client_name' => str_repeat('a', 70 * 1024)]));
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse($body))->resolve(self::CLIENT_ID);
    }

    public function testRejectsOversizedDocumentWithoutContentLength(): void
    {
        // the cap is enforced on the bytes actually read, not on a header
        $body = json_encode($this->document(['client_name' => str_repeat('a', 64 * 1024)]));
        self::assertGreaterThan(64 * 1024, strlen($body));
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse($body))->resolve(self::CLIENT_ID);
    }

    public function testRejectsRedirectResponses(): void
    {
        $response = new Response(302, ['Location' => 'https://evil.example/doc', 'Content-Type' => 'application/json'], json_encode($this->document()));
        $this->expectException(UnknownClient::class);
        $this->resolver($response)->resolve(self::CLIENT_ID);
    }

    public function testRejectsNon200(): void
    {
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse($this->document(), 404))->resolve(self::CLIENT_ID);
    }

    public function testRejectsNonJsonContentType(): void
    {
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse($this->document(), 200, 'text/html'))->resolve(self::CLIENT_ID);
    }

    public function testAcceptsJsonContentTypeWithCharset(): void
    {
        $client = $this->resolver($this->jsonResponse($this->document(), 200, 'application/json; charset=utf-8'))->resolve(self::CLIENT_ID);
        self::assertSame(self::CLIENT_ID, $client->getIdentifier());
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse('{nope'))->resolve(self::CLIENT_ID);
    }

    public function testRejectsJsonThatIsNotAnObject(): void
    {
        $this->expectException(UnknownClient::class);
        $this->resolver($this->jsonResponse('"x"'))->resolve(self::CLIENT_ID);
    }

    public function testRejectsWhenHttpClientFails(): void
    {
        $failure = new class('boom') extends \RuntimeException implements ClientExceptionInterface {
        };
        $this->expectException(UnknownClient::class);
        $this->resolver($failure)->resolve(self::CLIENT_ID);
    }

    public function testCachesDocument(): void
    {
        $resolver = $this->resolver($this->jsonResponse($this->document()));
        $first = $resolver->resolve(self::CLIENT_ID);
        $second = $resolver->resolve(self::CLIENT_ID);

        self::assertCount(1, $this->requests);
        self::assertSame($first->getRedirectUri(), $second->getRedirectUri());
        self::assertSame($first->getName(), $second->getName());
    }

    public function testDoesNotCacheInvalidDocuments(): void
    {
        $resolver = $this->resolver($this->jsonResponse($this->document(['client_id' => 'https://claude.ai/other'])));
        for ($i = 0; $i < 2; $i++) {
            try {
                $resolver->resolve(self::CLIENT_ID);
                self::fail('Expected UnknownClient');
            } catch (UnknownClient) {
            }
        }
        self::assertSame([], $this->cacheData);
        self::assertCount(2, $this->requests);
    }

    public function testCachedRedirectUrisAreCheckedAgainstCurrentPolicy(): void
    {
        $this->resolver($this->jsonResponse($this->document()))->resolve(self::CLIENT_ID);
        self::assertCount(1, $this->requests);

        // same cache, but loopback redirects are now switched off: the cached entry must not be trusted,
        // so the resolver refetches (through the stub, never the network) and rejects the document
        $strict = $this->resolver($this->jsonResponse($this->document()), ['allowLoopbackRedirects' => false]);
        try {
            $strict->resolve(self::CLIENT_ID);
            self::fail('Expected UnknownClient');
        } catch (UnknownClient) {
            self::assertCount(2, $this->requests);
        }
    }

    public function testClientNameIsCappedAndStrippedOfControlCharacters(): void
    {
        $name = "Evil\n\x1b[31m" . str_repeat('x', 300);
        $client = $this->resolver($this->jsonResponse($this->document(['client_name' => $name])))->resolve(self::CLIENT_ID);
        self::assertSame(100, mb_strlen($client->getName()));
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $client->getName());
    }

    public function testControlOnlyNameFallsBackToHost(): void
    {
        $client = $this->resolver($this->jsonResponse($this->document(['client_name' => "\n\t"])))->resolve(self::CLIENT_ID);
        self::assertSame('claude.ai', $client->getName());
    }
}
