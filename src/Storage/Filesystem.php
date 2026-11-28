<?php

namespace App\Storage;

use App\Http\ApiException;

/**
 * Contents of the objects on disk, under random names:
 * <root>/<bucket id>/<aa>/<bb>/<32 hex>. The database maps keys to them, so
 * keys never become file paths.
 *
 * Encrypted contents (data key given): "FENC1", the chunk size (uint32, big
 * endian), the secretstream header, then the chunks of the content, each
 * encrypted and authenticated, the last one tagged final (truncation is
 * detected).
 */
final class Filesystem
{
    private const COPY_CHUNK = 1024 * 1024;
    private const MAGIC = 'FENC1';
    private const HEAD_LENGTH = 4096;

    /**
     * @param int $chunkSize plaintext size of the encrypted chunks (stored in
     *     each file: changing it does not affect existing contents)
     */
    public function __construct(private string $root, private int $chunkSize = 65536)
    {
        if ($chunkSize < 1 || $chunkSize > 16 * 1024 * 1024) {
            throw new \InvalidArgumentException('The encryption chunk size must be between 1 byte and 16 MiB');
        }
    }

    /**
     * Copies the stream to a new file of the bucket, encrypted when a data
     * key is given.
     *
     * @param resource $input
     * @return array{path: string, size: int, etag: string, head: string} path
     *     relative to the root; size, etag (MD5) and head (first bytes, to
     *     guess the type) of the plaintext
     *
     * @throws ApiException when the content is larger than $maxSize
     */
    public function write(int $bucketId, $input, int $maxSize, ?string $dataKey = null): array
    {
        $tmpDir = $this->root . '/.tmp';
        $this->ensureDirectory($tmpDir);

        $tmp = tempnam($tmpDir, 'upload');
        if ($tmp === false) {
            throw new \RuntimeException('Cannot create a temporary file in ' . $tmpDir);
        }

        try {
            $output = fopen($tmp, 'wb');
            if ($output === false) {
                throw new \RuntimeException('Cannot write ' . $tmp);
            }

            $hash = hash_init('md5');
            $size = 0;
            $head = '';
            $state = null;
            $buffer = '';
            try {
                if ($dataKey !== null) {
                    [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($dataKey);
                    self::put($output, self::MAGIC . pack('N', $this->chunkSize) . $header);
                }

                while (!feof($input)) {
                    $chunk = fread($input, self::COPY_CHUNK);
                    if ($chunk === false) {
                        throw new \RuntimeException('Cannot read the request body');
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $size += strlen($chunk);
                    if ($size > $maxSize) {
                        throw self::tooLarge($maxSize);
                    }
                    hash_update($hash, $chunk);
                    if (strlen($head) < self::HEAD_LENGTH) {
                        $head .= substr($chunk, 0, self::HEAD_LENGTH - strlen($head));
                    }

                    if ($state === null) {
                        self::put($output, $chunk);
                        continue;
                    }
                    // Keep data back: the last chunk is pushed as final
                    $buffer .= $chunk;
                    while (strlen($buffer) > $this->chunkSize) {
                        self::put($output, sodium_crypto_secretstream_xchacha20poly1305_push($state, substr($buffer, 0, $this->chunkSize)));
                        $buffer = substr($buffer, $this->chunkSize);
                    }
                }

                if ($state !== null) {
                    self::put($output, sodium_crypto_secretstream_xchacha20poly1305_push(
                        $state,
                        $buffer,
                        '',
                        SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
                    ));
                }
            } finally {
                fclose($output);
                if (is_string($state)) {
                    sodium_memzero($state);
                }
            }

            $name = bin2hex(random_bytes(16));
            $relative = sprintf('%d/%s/%s/%s', $bucketId, substr($name, 0, 2), substr($name, 2, 2), $name);
            $target = $this->absolute($relative);
            $this->ensureDirectory(dirname($target));

            if (!rename($tmp, $target)) {
                throw new \RuntimeException('Cannot move the upload to ' . $target);
            }
            @chmod($target, 0644);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }

        return ['path' => $relative, 'size' => $size, 'etag' => hash_final($hash), 'head' => $head];
    }

    /**
     * Plaintext of an encrypted content, chunk by chunk. Throws when the
     * file is not encrypted with this key, altered or truncated.
     *
     * @return \Generator<int, string>
     */
    public function readEncrypted(string $relative, string $dataKey): \Generator
    {
        $path = $this->absolute($relative);
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Cannot read ' . $path);
        }

        try {
            $prefixLength = strlen(self::MAGIC) + 4 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
            $prefix = self::read($input, $prefixLength);
            if (strlen($prefix) !== $prefixLength || !str_starts_with($prefix, self::MAGIC)) {
                throw new \RuntimeException('Not an encrypted content: ' . $relative);
            }
            $chunkSize = unpack('N', substr($prefix, strlen(self::MAGIC), 4))[1];
            if ($chunkSize < 1 || $chunkSize > 16 * 1024 * 1024) {
                throw new \RuntimeException('Invalid chunk size in ' . $relative);
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($prefix, strlen(self::MAGIC) + 4), $dataKey);

            while (true) {
                $cipher = self::read($input, $chunkSize + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                if ($cipher === '') {
                    throw new \RuntimeException('Truncated encrypted content: ' . $relative);
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher);
                if ($result === false) {
                    throw new \RuntimeException('Altered encrypted content, or wrong key: ' . $relative);
                }
                [$plain, $tag] = $result;
                if ($plain !== '') {
                    yield $plain;
                }
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if (self::read($input, 1) !== '') {
                        throw new \RuntimeException('Data after the end of the encrypted content: ' . $relative);
                    }

                    return;
                }
            }
        } finally {
            fclose($input);
        }
    }

    public function absolute(string $relative): string
    {
        return $this->root . '/' . $relative;
    }

    public function delete(string $relative): void
    {
        $path = $this->absolute($relative);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public static function tooLarge(int $maxSize): ApiException
    {
        return new ApiException(413, 'EntityTooLarge', sprintf('Objects are limited to %d bytes', $maxSize));
    }

    /**
     * @param resource $output
     */
    private static function put($output, string $data): void
    {
        if ($data !== '' && fwrite($output, $data) !== strlen($data)) {
            throw new \RuntimeException('Cannot write the content (disk full?)');
        }
    }

    /**
     * Reads $length bytes, fewer at the end of the file.
     *
     * @param resource $input
     */
    private static function read($input, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && !feof($input)) {
            $chunk = fread($input, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the directory ' . $directory);
        }
    }
}
