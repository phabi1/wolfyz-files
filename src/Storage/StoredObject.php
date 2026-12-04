<?php

namespace App\Storage;

final class StoredObject
{
    public function __construct(
        public readonly int $bucketId,
        public readonly string $key,
        public readonly string $storagePath,
        public readonly int $size,
        public readonly string $contentType,
        public readonly string $etag,
        public readonly \DateTimeImmutable $updatedAt,
        // Data key encrypted with the master key, null: stored in clear
        public readonly ?string $encryptionKey = null,
    ) {
    }

    public function isEncrypted(): bool
    {
        return $this->encryptionKey !== null;
    }

    /**
     * @return array{key: string, size: int, content_type: string, etag: string, last_modified: string, encrypted: bool}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'size' => $this->size,
            'content_type' => $this->contentType,
            'etag' => $this->etag,
            'last_modified' => $this->updatedAt->format(DATE_ATOM),
            'encrypted' => $this->isEncrypted(),
        ];
    }
}
