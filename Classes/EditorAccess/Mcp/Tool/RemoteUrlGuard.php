<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp\Tool;

use Psr\Log\LoggerInterface;
use UpAssist\Neos\Mcp\EditorAccess\OAuth\BoundedStreamHttpClient;
use UpAssist\Neos\Mcp\Service\BridgeException;
use UpAssist\Neos\Mcp\Service\Content\UploadSource;

/**
 * Downloads a file for neos_upload_asset (Editor access) without opening the server's network to the caller (SSRF).
 *
 * - Only `https://` on port 443, no user info.
 * - The host is resolved ONCE. Every address it resolves to must be public: no loopback, private, link-local,
 *   unique-local, CGNAT (100.64.0.0/10), "this network" (0.0.0.0/8), multicast, documentation, benchmarking or reserved
 *   ranges, and for IPv6 only global unicast (2000::/3) outside of 6to4, Teredo and documentation, which also rules out
 *   IPv4-mapped (::ffff:0:0/96), IPv4-compatible and NAT64 (64:ff9b::/96) addresses.
 * - The download connects to exactly that checked address (curl CURLOPT_CONNECT_TO with an empty source host, which
 *   matches whatever name curl parses from the URL), so a DNS answer that changes between the check and the connection
 *   (DNS rebinding) is never used; after the transfer the address curl actually used (CURLINFO_PRIMARY_IP) must be
 *   that address. Host names ending in a dot are refused, so the URL curl sees and the host that was checked agree. The URL keeps its host name, so TLS (SNI and
 *   certificate check) and the Host header are those of the host. Proxies from the environment are switched off: a
 *   proxy would resolve the host itself.
 * - No redirects (a 3xx is an error), TLS verification on, total timeout, and at most MAX_BYTES (the transfer is
 *   aborted as soon as it gets larger).
 *
 * The resolver can be replaced (tests); the default asks the system resolver for A and AAAA records.
 */
final class RemoteUrlGuard
{
    public const MAX_BYTES = UploadSource::MAX_URL_BYTES;
    public const TIMEOUT_SECONDS = 20;

    /**
     * IPv4 ranges that are never fetched from.
     */
    private const DENIED_IPV4 = [
        '0.0.0.0/8',        // "this network"
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // CGNAT (shared address space)
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local (cloud metadata services)
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // documentation
        '192.88.99.0/24',   // 6to4 relay anycast
        '192.168.0.0/16',   // private
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation
        '203.0.113.0/24',   // documentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, broadcast
    ];

    /**
     * IPv6: only global unicast (2000::/3), minus these.
     */
    private const DENIED_IPV6 = [
        '2001::/23',        // IETF protocol assignments (Teredo 2001::/32, benchmarking, ORCHID, …)
        '2001:db8::/32',    // documentation
        '2002::/16',        // 6to4 (embeds an IPv4 address)
        '3fff::/20',        // documentation
    ];

    /** @var \Closure(string): list<string> */
    private \Closure $resolver;

    /**
     * @param (\Closure(string): list<string>)|null $resolver host name => IP addresses
     */
    public function __construct(?\Closure $resolver = null, private readonly ?LoggerInterface $logger = null)
    {
        $this->resolver = $resolver ?? self::systemResolver(...);
    }

    /**
     * @throws BridgeException 400 when the URL may not be fetched
     */
    public function assertAllowed(string $url): void
    {
        $this->resolve($url);
    }

    /**
     * Checks the URL and resolves its host once: the address the download must connect to.
     *
     * @return array{host: string, port: int, ip: string}
     * @throws BridgeException 400 when the URL may not be fetched
     */
    public function resolve(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || ($parts['host'] ?? '') === '') {
            throw self::refused('url must be an https URL');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw self::refused('url must not contain a user name or password');
        }
        $port = (int)($parts['port'] ?? 443);
        if ($port !== 443) {
            throw self::refused('url must use the standard https port 443');
        }
        $host = strtolower((string)$parts['host']);
        if (str_ends_with($host, '.')) {
            // "host." is the same name to DNS, but not to every parser: refuse rather than check one name and fetch another
            throw self::refused('url host must not end with a dot');
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            throw self::refused('url points to this server');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host);
        if ($addresses === []) {
            throw self::refused('url host cannot be resolved: ' . $host);
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                throw self::refused('url points to a private, local or reserved address');
            }
        }
        // prefer IPv4: more servers are reachable over it
        $ipv4 = array_values(array_filter($addresses, static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        $ip = $ipv4[0] ?? $addresses[0];

        return ['host' => $host, 'port' => $port, 'ip' => (string)inet_ntop((string)inet_pton($ip))];
    }

    /**
     * Downloads the URL from the address resolve() checked.
     *
     * @return array{binary: string, filename: string}
     * @throws BridgeException 400 when the URL may not be fetched or the download fails
     */
    public function fetch(string $url): array
    {
        $target = $this->resolve($url);
        if (!function_exists('curl_init')) {
            throw new BridgeException(500, 'ext-curl is required to download a url', [], 'Internal Server Error');
        }

        $statusCode = 0;
        $body = '';
        $options = $this->curlOptions($url, $target);
        $options[CURLOPT_HEADERFUNCTION] = static function ($curl, string $line) use (&$statusCode): int {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $statusCode = (int)$m[1];
            }
            return strlen($line);
        };
        $options[CURLOPT_WRITEFUNCTION] = static function ($curl, string $chunk) use (&$body): int {
            $body .= $chunk;
            // returning less than the chunk length aborts the transfer
            return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
        };

        $curl = curl_init();
        curl_setopt_array($curl, $options);
        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        $primaryIp = (string)curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        unset($curl); // no curl_close(): a no-op since PHP 8.0, deprecated in 8.5

        if (strlen($body) > self::MAX_BYTES) {
            throw self::refused(sprintf('url content is larger than %d MiB', self::MAX_BYTES / 1048576));
        }
        if ($ok === false) {
            // no details for the caller: connection errors would tell which internal ports are open
            $this->logFailedDownload($url, $target['ip'], $errno);
            throw self::refused('url could not be downloaded');
        }
        self::assertConnectedTo($target['ip'], $primaryIp);
        if ($statusCode >= 300 && $statusCode < 400) {
            throw self::refused('url redirects (HTTP ' . $statusCode . '); redirects are not followed, pass the final URL');
        }
        if ($statusCode < 200 || $statusCode >= 300) {
            throw self::refused('url could not be downloaded (HTTP ' . $statusCode . ')');
        }
        if ($body === '') {
            throw self::refused('url returned no content');
        }
        $filename = basename(rawurldecode((string)(parse_url($url, PHP_URL_PATH) ?? '')));
        return ['binary' => $body, 'filename' => $filename];
    }

    /**
     * The curl options of a download from the checked address (without the header and write callbacks).
     *
     * @param array{host: string, port: int, ip: string} $target
     * @return array<int, mixed>
     */
    public function curlOptions(string $url, array $target): array
    {
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        return [
            CURLOPT_URL => $url,
            // connect to exactly the checked address, whatever host name curl reads from the URL (empty source host and
            // port match any); SNI, certificate check and Host stay those of the URL's host name
            CURLOPT_CONNECT_TO => ['::' . $ip . ':' . $target['port']],
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_TIMEOUT_MS => self::TIMEOUT_SECONDS * 1000,
            CURLOPT_CONNECTTIMEOUT_MS => 5000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXFILESIZE => self::MAX_BYTES,
            CURLOPT_USERAGENT => BoundedStreamHttpClient::userAgent(),
        ] + BoundedStreamHttpClient::protocolOptions(false);
    }

    /**
     * Logs a failed transfer without anything secret: the URL only as scheme, host, port and path (no user info,
     * query or fragment, which can hold signatures or tokens), plus the pinned address and curl's error number.
     * curl's error text is left out, it can repeat the URL.
     */
    public function logFailedDownload(string $url, string $pinnedIp, int $errno): void
    {
        $this->logger?->info(sprintf('Editor access: download of %s from %s failed: curl error %d', self::redactUrl($url), $pinnedIp, $errno));
    }

    /**
     * scheme://host[:port]/path of a URL, for logs.
     */
    public static function redactUrl(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host'])) {
            return '(invalid url)';
        }
        $host = strtolower($parts['host']);
        $host = str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host;
        $scheme = strtolower($parts['scheme'] ?? 'https');
        $port = isset($parts['port']) && !($scheme === 'https' && $parts['port'] === 443) && !($scheme === 'http' && $parts['port'] === 80) ? ':' . $parts['port'] : '';
        return $scheme . '://' . $host . $port . ($parts['path'] ?? '');
    }

    /**
     * The address curl connected to must be the checked one; anything else (or none) fails the download.
     *
     * @throws BridgeException 400
     */
    public static function assertConnectedTo(string $pinnedIp, string $primaryIp): void
    {
        $pinned = @inet_pton($pinnedIp);
        $used = @inet_pton(trim($primaryIp, '[]'));
        if ($pinned === false || $used === false || $pinned !== $used) {
            throw self::refused('url could not be downloaded');
        }
    }

    public static function isPublicAddress(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            foreach (self::DENIED_IPV4 as $range) {
                if (self::inRange($packed, $range)) {
                    return false;
                }
            }
            return true;
        }
        if (!self::inRange($packed, '2000::/3')) {
            // loopback, unspecified, IPv4-mapped/-compatible, NAT64, unique-local, link-local, multicast, …
            return false;
        }
        foreach (self::DENIED_IPV6 as $range) {
            if (self::inRange($packed, $range)) {
                return false;
            }
        }
        return true;
    }

    private static function inRange(string $packedAddress, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $packedNetwork = (string)inet_pton($network);
        if (strlen($packedNetwork) !== strlen($packedAddress)) {
            return false;
        }
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        if (substr($packedAddress, 0, $bytes) !== substr($packedNetwork, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($packedAddress[$bytes]) & $mask) === (ord($packedNetwork[$bytes]) & $mask);
    }

    /**
     * A and AAAA records of the host, as the system resolver returns them (also /etc/hosts for IPv4).
     *
     * @return list<string>
     */
    private static function systemResolver(string $host): array
    {
        $addresses = [];
        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }
        $records = @dns_get_record($host, DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }
        return array_values(array_unique($addresses));
    }

    private static function refused(string $message): BridgeException
    {
        return new BridgeException(400, $message, [], 'Bad Request');
    }
}
