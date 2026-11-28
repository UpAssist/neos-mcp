<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Functional\EditorAccess\OAuth;

use GuzzleHttp\Psr7\HttpFactory;
use Neos\Flow\Tests\FunctionalTestCase;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\BoundedStreamHttpClient;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\ClientMetadataFetchFailed;

/**
 * Tests the guarantees of the metadata HTTP client against a local `php -S` server over plain http
 * (the client only allows that for 127.0.0.1 through a test-only constructor flag).
 * TLS verification and the https-only restriction against remote hosts cannot be tested locally.
 */
class BoundedStreamHttpClientTest extends FunctionalTestCase
{
    private static mixed $process = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        self::$process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/../../Fixtures/HttpClientRouter.inc'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['PHP_CLI_SERVER_WORKERS' => '8'] + getenv()
        );
        for ($i = 0; $i < 50; $i++) {
            try {
                $connection = stream_socket_client('tcp://127.0.0.1:' . self::$port, $errno, $errstr, 0.2);
            } catch (\Throwable) {
                $connection = false; // Flow turns the connection warning into an exception
            }
            if ($connection) {
                fclose($connection);
                return;
            }
            usleep(100000);
        }
        self::fail('Test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$process)) {
            // php -S forks workers that keep running (and keep proc_close waiting): kill them first
            $pid = proc_get_status(self::$process)['pid'];
            exec('pkill -9 -P ' . (int)$pid . ' 2>/dev/null');
            proc_terminate(self::$process, 9);
            proc_close(self::$process);
        }
        parent::tearDownAfterClass();
    }

    private function client(int $maxBytes = 65536): BoundedStreamHttpClient
    {
        $factory = new HttpFactory();
        return new BoundedStreamHttpClient(5.0, $maxBytes, $factory, $factory, true);
    }

    private function get(string $path, ?BoundedStreamHttpClient $client = null)
    {
        $request = (new HttpFactory())->createRequest('GET', 'http://127.0.0.1:' . self::$port . $path);
        return ($client ?? $this->client())->sendRequest($request);
    }

    public function testSendsItsUserAgent(): void
    {
        $response = $this->get('/echo-user-agent');

        $userAgent = json_decode((string)$response->getBody(), true)['userAgent'] ?? null;
        self::assertIsString($userAgent);
        self::assertMatchesRegularExpression('#^UpAssist\.Neos\.Mcp/[A-Za-z0-9.+_-]+$#', $userAgent);
        self::assertSame(BoundedStreamHttpClient::userAgent(), $userAgent);
    }

    public function testKeepsAUserAgentTheRequestAlreadyHas(): void
    {
        $request = (new HttpFactory())->createRequest('GET', 'http://127.0.0.1:' . self::$port . '/echo-user-agent')->withHeader('User-Agent', 'Custom/1');

        $response = $this->client()->sendRequest($request);

        self::assertSame('Custom/1', json_decode((string)$response->getBody(), true)['userAgent'] ?? null);
    }

    public function testReturnsSuccessfulJsonResponse(): void
    {
        $response = $this->get('/ok');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"ok":true}', (string)$response->getBody());
    }

    public function testDoesNotFollowRedirects(): void
    {
        $response = $this->get('/redirect');
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/ok', $response->getHeaderLine('Location'));
        self::assertSame('', (string)$response->getBody());
    }

    public function testStopsReadingAtTheCap(): void
    {
        $response = $this->get('/big', $this->client(65536));
        $length = strlen((string)$response->getBody());
        self::assertGreaterThan(65536, $length, 'the caller must be able to see that the cap was exceeded');
        self::assertLessThan(2000000, $length, 'the body must not be read in full');
        self::assertLessThan(65536 + 1048576, $length);
    }

    public function testSlowHeadersTimeOutWithinTotalDeadline(): void
    {
        $start = microtime(true);
        try {
            $this->get('/slow-headers');
            self::fail('Expected ClientMetadataFetchFailed');
        } catch (ClientMetadataFetchFailed) {
            self::assertLessThan(5.5, microtime(true) - $start);
        }
    }

    public function testSlowBodyTimesOutWithinTotalDeadline(): void
    {
        $start = microtime(true);
        try {
            $this->get('/slow-body');
            self::fail('Expected ClientMetadataFetchFailed');
        } catch (ClientMetadataFetchFailed) {
            self::assertLessThan(5.5, microtime(true) - $start);
        }
    }

    public function testExposesContentTypeSoTheResolverCanRejectIt(): void
    {
        $response = $this->get('/html');
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
    }

    public function testPlainHttpIsRefusedByDefault(): void
    {
        $factory = new HttpFactory();
        $client = new BoundedStreamHttpClient(5.0, 65536, $factory, $factory);
        $this->expectException(ClientMetadataFetchFailed::class);
        $client->sendRequest($factory->createRequest('GET', 'http://127.0.0.1:' . self::$port . '/ok'));
    }

    public function testNonLoopbackHttpIsRefusedEvenInTestMode(): void
    {
        $this->expectException(ClientMetadataFetchFailed::class);
        $this->client()->sendRequest((new HttpFactory())->createRequest('GET', 'http://example.com/'));
    }
}
