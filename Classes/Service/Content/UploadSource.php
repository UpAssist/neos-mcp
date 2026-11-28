<?php
declare(strict_types=1);

namespace UpAssist\Neos\Mcp\Service\Content;

use Neos\Flow\Annotations as Flow;
use UpAssist\Neos\Mcp\Service\BridgeException;

/**
 * Where the bytes of an uploaded asset come from: a local file, a URL or base64 content.
 * Create one with a named constructor; AssetService::uploadAsset() reads it.
 *
 * A local path is only for callers that are trusted to read the server's files (e.g. a CLI);
 * the Editor access tools must not offer it to users.
 *
 * Not proxied: it is a plain value object with a private constructor, and Flow 8.3's proxy subclass would make
 * `new self()` yield the unproxied parent, which then fails the type hints.
 *
 * @Flow\Proxy(false)
 */
final class UploadSource
{
    /** The upload limit of the bridge for downloaded files (20 MiB); Editor access uses it too. */
    public const MAX_URL_BYTES = 20971520;

    private function __construct(
        private readonly string $type,
        private readonly string $value,
        private readonly string $filename,
    ) {
    }

    public static function fromLocalPath(string $path): self
    {
        return new self('path', $path, '');
    }

    public static function fromUrl(string $url): self
    {
        return new self('url', $url, '');
    }

    public static function fromBase64(string $data, string $filename): self
    {
        return new self('base64', $data, $filename);
    }

    /**
     * @return array{binary: string, filename: string}
     * @throws BridgeException 400 when the source is empty, unreadable or not valid
     */
    public function read(): array
    {
        return match ($this->type) {
            'base64' => $this->readBase64(),
            'path' => $this->readPath(),
            default => $this->readUrl(),
        };
    }

    private function readBase64(): array
    {
        if ($this->filename === '' || $this->value === '') {
            throw new BridgeException(400, 'filename and content (base64) are required', [], 'Bad Request');
        }
        $filename = basename(str_replace('\\', '/', $this->filename));
        $binary = base64_decode($this->value, true);
        if ($binary === false || $binary === '') {
            throw new BridgeException(400, 'content is not valid base64', [], 'Bad Request');
        }
        return ['binary' => $binary, 'filename' => $filename];
    }

    private function readPath(): array
    {
        if ($this->value === '' || !is_file($this->value) || !is_readable($this->value)) {
            throw new BridgeException(400, 'File not found or not readable: ' . $this->value, [], 'Bad Request');
        }
        $binary = file_get_contents($this->value);
        if ($binary === false || $binary === '') {
            throw new BridgeException(400, 'File is empty or not readable: ' . $this->value, [], 'Bad Request');
        }
        return ['binary' => $binary, 'filename' => basename($this->value)];
    }

    private function readUrl(): array
    {
        $parts = parse_url($this->value);
        $scheme = is_array($parts) ? strtolower((string)($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new BridgeException(400, 'url must be an http or https URL', [], 'Bad Request');
        }
        // Server-side fetch: refuse hosts inside of the own network (no SSRF), and do not follow redirects.
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if ($addresses === []) {
            throw new BridgeException(400, 'url host cannot be resolved: ' . $host, [], 'Bad Request');
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new BridgeException(400, 'url points to a private or reserved address', [], 'Bad Request');
            }
        }

        $handle = @fopen($this->value, 'rb', false, stream_context_create(['http' => [
            'timeout' => 20,
            'follow_location' => 0,
            'ignore_errors' => false,
        ]]));
        if ($handle === false) {
            throw new BridgeException(400, 'url could not be downloaded: ' . $this->value, [], 'Bad Request');
        }
        $binary = stream_get_contents($handle, self::MAX_URL_BYTES + 1);
        fclose($handle);
        if ($binary === false || $binary === '') {
            throw new BridgeException(400, 'url returned no content: ' . $this->value, [], 'Bad Request');
        }
        if (strlen($binary) > self::MAX_URL_BYTES) {
            throw new BridgeException(400, 'url content is larger than 20 MB', [], 'Bad Request');
        }
        $filename = basename(rawurldecode((string)($parts['path'] ?? '')));
        return ['binary' => $binary, 'filename' => $filename !== '' ? $filename : 'download'];
    }
}
