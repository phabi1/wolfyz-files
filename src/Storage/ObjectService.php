<?php

namespace App\Storage;

use App\Bucket\Bucket;
use App\Http\ApiException;

/**
 * Writes, reads and deletes objects: content on disk, metadata in the
 * database. Contents of private buckets are encrypted (see Encryption).
 */
final class ObjectService
{
    private const TYPES = [
        'avif' => 'image/avif',
        'bmp' => 'image/bmp',
        'css' => 'text/css',
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'gif' => 'image/gif',
        'heic' => 'image/heic',
        'htm' => 'text/html',
        'html' => 'text/html',
        'ico' => 'image/vnd.microsoft.icon',
        'jpeg' => 'image/jpeg',
        'jpg' => 'image/jpeg',
        'js' => 'text/javascript',
        'json' => 'application/json',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'svg' => 'image/svg+xml',
        'txt' => 'text/plain',
        'webm' => 'video/webm',
        'webp' => 'image/webp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xml' => 'application/xml',
        'zip' => 'application/zip',
    ];

    public function __construct(
        private ObjectRepository $objects,
        private Filesystem $filesystem,
        private int $maxSize,
        private ?Encryption $encryption = null,
    ) {
    }

    public function maxSize(): int
    {
        return $this->maxSize;
    }

    /**
     * @param resource $content
     * @param string|null $contentType null: guessed from the key extension,
     *     then from the content
     */
    public function put(Bucket $bucket, string $key, $content, ?string $contentType = null): StoredObject
    {
        if ($contentType !== null && !self::isValidContentType($contentType)) {
            throw ApiException::badRequest('InvalidContentType', 'Invalid Content-Type');
        }

        [$dataKey, $encryptionKey] = $bucket->public ? [null, null] : $this->encryption()->newDataKey();

        $written = $this->filesystem->write($bucket->id, $content, $this->maxSize, $dataKey);

        try {
            $contentType ??= $this->guessContentType($key, $written['head']);
            [$object, $replaced] = $this->objects->save(
                $bucket,
                $key,
                $written['path'],
                $written['size'],
                $contentType,
                $written['etag'],
                $encryptionKey,
            );
        } catch (\Throwable $e) {
            $this->filesystem->delete($written['path']);
            throw $e;
        }

        if ($replaced !== null) {
            $this->filesystem->delete($replaced);
        }

        return $object;
    }

    public function delete(Bucket $bucket, string $key): bool
    {
        $object = $this->objects->delete($bucket, $key);
        if ($object === null) {
            return false;
        }
        $this->filesystem->delete($object->storagePath);

        return true;
    }

    public function path(StoredObject $object): string
    {
        return $this->filesystem->absolute($object->storagePath);
    }

    /**
     * Plaintext of an encrypted object, chunk by chunk. The key and the
     * first chunk are checked before returning, so that errors happen
     * before the response starts.
     *
     * @return \Generator<int, string>
     */
    public function readEncrypted(StoredObject $object): \Generator
    {
        $chunks = $this->filesystem->readEncrypted(
            $object->storagePath,
            $this->encryption()->unwrap((string) $object->encryptionKey),
        );
        $chunks->current();

        return $chunks;
    }

    /**
     * Encrypts an object stored in clear (bucket made private).
     *
     * @return bool false when the object was already encrypted, or replaced
     *     meanwhile
     */
    public function encryptStored(Bucket $bucket, StoredObject $object): bool
    {
        if ($object->isEncrypted()) {
            return false;
        }

        [$dataKey, $encryptionKey] = $this->encryption()->newDataKey();
        $input = @fopen($this->path($object), 'rb');
        if ($input === false) {
            throw new \RuntimeException('Cannot read ' . $this->path($object));
        }
        try {
            $written = $this->filesystem->write($bucket->id, $input, PHP_INT_MAX, $dataKey);
        } finally {
            fclose($input);
        }

        if ($written['etag'] !== $object->etag
            || !$this->objects->replaceStorage($bucket, $object->key, $object->storagePath, $written['path'], $encryptionKey)
        ) {
            $this->filesystem->delete($written['path']);

            return false;
        }
        $this->filesystem->delete($object->storagePath);

        return true;
    }

    private function encryption(): Encryption
    {
        return $this->encryption ?? throw new \RuntimeException(
            'The contents of private buckets are encrypted: set storage.encryption_key (bin/console encryption:generate-key)',
        );
    }

    public static function isValidContentType(string $contentType): bool
    {
        return strlen($contentType) <= 255
            && (bool) preg_match('#^[A-Za-z0-9][\w.+-]*/[\w.+-]+(\s*;\s*[\w.+-]+=("[^"\r\n]*"|[\w.+-]+))*$#', $contentType);
    }

    /**
     * Media type without parameters, lowercase: "Text/Plain; charset=UTF-8"
     * becomes "text/plain".
     */
    public static function mediaType(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType, 2)[0]));
    }

    /**
     * @param string $head first bytes of the content
     */
    private function guessContentType(string $key, string $head): string
    {
        $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        if (isset(self::TYPES[$extension])) {
            return self::TYPES[$extension];
        }
        if (class_exists(\finfo::class)) {
            $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
            if (is_string($type) && self::isValidContentType($type)) {
                return $type;
            }
        }

        return 'application/octet-stream';
    }
}
