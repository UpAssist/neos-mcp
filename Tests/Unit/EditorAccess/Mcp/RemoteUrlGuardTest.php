<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Tests\Unit\EditorAccess\Mcp;

use Neos\Flow\Tests\UnitTestCase;
use Psr\Log\AbstractLogger;
use UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool\RemoteUrlGuard;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Server-side download for neos_upload_asset: https only, public addresses only, and the connection goes to exactly
 * the address that was checked (no DNS rebinding between the check and the download).
 */
class RemoteUrlGuardTest extends UnitTestCase
{
    /** @var array<string, list<string>> */
    private const DNS = [
        'public.example' => ['93.184.216.34'],
        'v6.example' => ['2606:2800:220:1:248:1893:25c8:1946'],
        'localhost' => ['127.0.0.1', '::1'],
        'mixed.example' => ['93.184.216.34', '10.0.0.5'],
        'rebind.example' => ['192.168.1.10'],
        'metadata.example' => ['169.254.169.254'],
    ];

    private function guard(): RemoteUrlGuard
    {
        return new RemoteUrlGuard(static fn (string $host): array => self::DNS[$host] ?? []);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'http' => ['http://public.example/a.png'],
            'ftp' => ['ftp://public.example/a.png'],
            'file' => ['file:///etc/passwd'],
            'no scheme' => ['public.example/a.png'],
            'loopback v4' => ['https://127.0.0.1/a.png'],
            'loopback v4 other' => ['https://127.1.2.3/a.png'],
            'private 10' => ['https://10.0.0.1/a.png'],
            'private 172' => ['https://172.16.5.4/a.png'],
            'private 192' => ['https://192.168.0.1/a.png'],
            'loopback v6' => ['https://[::1]/a.png'],
            'unspecified v6' => ['https://[::]/a.png'],
            'localhost' => ['https://localhost/a.png'],
            'sub.localhost' => ['https://neos8.localhost/a.png'],
            'link-local v4' => ['https://169.254.169.254/latest/meta-data'],
            'link-local v6' => ['https://[fe80::1]/a.png'],
            'unique-local v6' => ['https://[fd00::1]/a.png'],
            'cgnat' => ['https://100.64.0.1/a.png'],
            'this network' => ['https://0.0.0.0/a.png'],
            'multicast v4' => ['https://224.0.0.1/a.png'],
            'multicast v6' => ['https://[ff02::1]/a.png'],
            'reserved v4' => ['https://240.0.0.1/a.png'],
            'broadcast' => ['https://255.255.255.255/a.png'],
            'documentation v4' => ['https://192.0.2.1/a.png'],
            'documentation v6' => ['https://[2001:db8::1]/a.png'],
            'ipv4-mapped v6' => ['https://[::ffff:127.0.0.1]/a.png'],
            'ipv4-mapped v6 hex' => ['https://[::ffff:7f00:1]/a.png'],
            'nat64' => ['https://[64:ff9b::a00:1]/a.png'],
            '6to4' => ['https://[2002:a00:1::]/a.png'],
            'resolves to a private address' => ['https://rebind.example/a.png'],
            'resolves to metadata service' => ['https://metadata.example/a.png'],
            'one of several addresses is private' => ['https://mixed.example/a.png'],
            'does not resolve' => ['https://nowhere.example/a.png'],
            'userinfo' => ['https://user:secret@public.example/a.png'],
            'other port' => ['https://public.example:8443/a.png'],
            'empty' => [''],
            'trailing dot' => ['https://public.example./a.png'],
            'trailing dot on a private name' => ['https://rebind.example./a.png'],
            'trailing dot on localhost' => ['https://localhost./a.png'],
        ];
    }

    /**
     * @test
     * @dataProvider refusedUrls
     */
    public function refusesUrl(string $url): void
    {
        $this->expectException(BridgeException::class);
        $this->guard()->assertAllowed($url);
    }

    /**
     * @test
     */
    public function allowsPublicHostsAndPinsTheCheckedAddress(): void
    {
        $guard = $this->guard();
        $guard->assertAllowed('https://public.example/images/a.png');
        $guard->assertAllowed('https://public.example:443/a.png');
        $guard->assertAllowed('https://v6.example/a.png');
        $guard->assertAllowed('https://93.184.216.34/a.png');

        self::assertSame(['host' => 'public.example', 'port' => 443, 'ip' => '93.184.216.34'], $guard->resolve('https://public.example/images/a.png'));
        self::assertSame(['host' => 'v6.example', 'port' => 443, 'ip' => '2606:2800:220:1:248:1893:25c8:1946'], $guard->resolve('https://v6.example/a.png'));
    }

    /**
     * The DNS is asked once; the connection uses that answer (CURLOPT_RESOLVE), so a second, different answer can
     * never be used for the download.
     *
     * @test
     */
    public function resolvesOnlyOnce(): void
    {
        $answers = [['93.184.216.34'], ['127.0.0.1']];
        $calls = 0;
        $guard = new RemoteUrlGuard(static function () use (&$answers, &$calls): array {
            $calls++;
            return array_shift($answers) ?? [];
        });

        $target = $guard->resolve('https://public.example/a.png');
        $options = $guard->curlOptions('https://public.example/a.png', $target);

        self::assertSame(1, $calls);
        self::assertSame(['::93.184.216.34:443'], $options[CURLOPT_CONNECT_TO]);
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $options, 'RESOLVE only applies to the exact host name it names');
    }

    /**
     * @test
     */
    public function curlOptionsConnectToThePinnedAddressOverVerifiedHttpsOnly(): void
    {
        $guard = $this->guard();
        $options = $guard->curlOptions('https://v6.example/a.png', $guard->resolve('https://v6.example/a.png'));

        self::assertSame(['::[2606:2800:220:1:248:1893:25c8:1946]:443'], $options[CURLOPT_CONNECT_TO]);
        self::assertSame('https://v6.example/a.png', $options[CURLOPT_URL], 'the URL keeps the host name: SNI and Host stay right');
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            self::assertSame('https', $options[constant('CURLOPT_PROTOCOLS_STR')]);
            self::assertSame('https', $options[constant('CURLOPT_REDIR_PROTOCOLS_STR')]);
            self::assertArrayNotHasKey(CURLOPT_PROTOCOLS, $options);
        } else {
            self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        }
        self::assertStringStartsWith('UpAssist.Neos.Mcp/', $options[CURLOPT_USERAGENT]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        self::assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        self::assertSame('', $options[CURLOPT_PROXY], 'no proxy from the environment: it would resolve the host itself');
        self::assertSame('*', $options[CURLOPT_NOPROXY]);
        self::assertGreaterThan(0, $options[CURLOPT_TIMEOUT_MS]);
        self::assertGreaterThan(0, $options[CURLOPT_CONNECTTIMEOUT_MS]);
    }

    /**
     * The pin has no source host, so it applies to whatever host name curl parses from the URL (case, IP literals).
     *
     * @test
     */
    public function pinDoesNotDependOnTheSpellingOfTheHost(): void
    {
        $guard = $this->guard();

        $upper = $guard->resolve('https://PUBLIC.Example/a.png');
        self::assertSame(['host' => 'public.example', 'port' => 443, 'ip' => '93.184.216.34'], $upper);
        self::assertSame(['::93.184.216.34:443'], $guard->curlOptions('https://PUBLIC.Example/a.png', $upper)[CURLOPT_CONNECT_TO]);

        $literal = $guard->resolve('https://[2606:2800:220:1:248:1893:25c8:1946]/a.png');
        self::assertSame('2606:2800:220:1:248:1893:25c8:1946', $literal['ip']);
        self::assertSame(['::[2606:2800:220:1:248:1893:25c8:1946]:443'], $guard->curlOptions('https://[2606:2800:220:1:248:1893:25c8:1946]/a.png', $literal)[CURLOPT_CONNECT_TO]);
    }

    /**
     * After the transfer: the address curl used must be the pinned one.
     *
     * @test
     */
    public function connectionToAnotherAddressFails(): void
    {
        RemoteUrlGuard::assertConnectedTo('93.184.216.34', '93.184.216.34');
        RemoteUrlGuard::assertConnectedTo('2606:2800:220:1:248:1893:25c8:1946', '2606:2800:0220:0001:0248:1893:25c8:1946');

        foreach (['10.0.0.5', '', '127.0.0.1', 'garbage'] as $used) {
            try {
                RemoteUrlGuard::assertConnectedTo('93.184.216.34', $used);
                self::fail('accepted ' . $used);
            } catch (BridgeException $e) {
                self::assertSame('url could not be downloaded', $e->getMessage(), 'no details for the caller');
            }
        }
    }

    /**
     * A failed download is logged without user info, query or fragment (signed URLs carry secrets there).
     *
     * @test
     */
    public function failureLogContainsNoSecretsOfTheUrl(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string)$message . json_encode($context);
            }
        };
        $guard = new RemoteUrlGuard(static fn (string $host): array => self::DNS[$host] ?? [], $logger);

        $guard->logFailedDownload('https://user:pass@public.example:443/files/a.png?X-Amz-Signature=secret&token=abc#frag', '93.184.216.34', 7);

        self::assertCount(1, $logger->messages);
        $message = $logger->messages[0];
        foreach (['secret', 'abc', 'frag', 'pass', 'user', 'X-Amz', '?', '#'] as $hidden) {
            self::assertStringNotContainsString($hidden, $message);
        }
        self::assertStringContainsString('https://public.example/files/a.png', $message);
        self::assertStringContainsString('93.184.216.34', $message);
        self::assertStringContainsString('curl error 7', $message);
    }

    /**
     * @test
     */
    public function redactUrlKeepsSchemeHostPortAndPathOnly(): void
    {
        self::assertSame('https://public.example/a.png', RemoteUrlGuard::redactUrl('https://u:p@PUBLIC.example/a.png?t=1#f'));
        self::assertSame('https://public.example:8443/a', RemoteUrlGuard::redactUrl('https://public.example:8443/a?x'));
        self::assertSame('https://[2606:2800::1]/a', RemoteUrlGuard::redactUrl('https://[2606:2800::1]/a?sig=s'));
        self::assertSame('(invalid url)', RemoteUrlGuard::redactUrl('not a url ?secret'));
    }

    /**
     * @test
     */
    public function maximumSizeIsTheUploadLimitOfTheBridge(): void
    {
        self::assertSame(20 * 1024 * 1024, RemoteUrlGuard::MAX_BYTES);
    }
}
