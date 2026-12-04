<?php

namespace App\Storage;

use App\Bucket\Bucket;
use App\Db\Database;

final class ObjectRepository
{
    private const PAGE = 500;

    public function __construct(private Database $db)
    {
    }

    public function find(Bucket $bucket, string $key): ?StoredObject
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM files_object WHERE bucket_id = ? AND object_key = ?',
            [$bucket->id, $key],
        );

        return $row ? $this->hydrate($row) : null;
    }

    public function hasObjects(Bucket $bucket): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM files_object WHERE bucket_id = ? LIMIT 1', [$bucket->id]) !== null;
    }

    /**
     * Creates or replaces the object.
     *
     * @param string|null $encryptionKey encrypted data key of the content
     *
     * @return array{0: StoredObject, 1: ?string} the object, and the storage
     *     path of the replaced content (to delete once saved)
     */
    public function save(Bucket $bucket, string $key, string $storagePath, int $size, string $contentType, string $etag, ?string $encryptionKey = null): array
    {
        $attempt = 0;
        while (true) {
            try {
                return $this->db->transaction(function () use ($bucket, $key, $storagePath, $size, $contentType, $etag, $encryptionKey) {
                    $now = Database::now();
                    $existing = $this->find($bucket, $key);
                    if ($existing) {
                        $this->db->execute(
                            'UPDATE files_object SET storage_path = ?, size = ?, content_type = ?, etag = ?, encryption_key = ?, updated_at = ?'
                            . ' WHERE bucket_id = ? AND object_key = ?',
                            [$storagePath, $size, $contentType, $etag, $encryptionKey, $now, $bucket->id, $key],
                        );
                    } else {
                        $this->db->execute(
                            'INSERT INTO files_object (bucket_id, object_key, storage_path, size, content_type, etag, encryption_key, created_at, updated_at)'
                            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            [$bucket->id, $key, $storagePath, $size, $contentType, $etag, $encryptionKey, $now, $now],
                        );
                    }

                    return [$this->find($bucket, $key), $existing?->storagePath];
                });
            } catch (\PDOException $e) {
                // Two uploads of a new key at the same time: the second one
                // replaces the first
                if (!Database::isUniqueViolation($e) || ++$attempt > 1) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Points the object to another copy of the same content (e.g. once
     * encrypted), unless it was replaced meanwhile.
     *
     * @return bool false when the object no longer has the content $oldPath
     */
    public function replaceStorage(Bucket $bucket, string $key, string $oldPath, string $newPath, ?string $encryptionKey): bool
    {
        return $this->db->execute(
            'UPDATE files_object SET storage_path = ?, encryption_key = ? WHERE bucket_id = ? AND object_key = ? AND storage_path = ?',
            [$newPath, $encryptionKey, $bucket->id, $key, $oldPath],
        ) === 1;
    }

    public function delete(Bucket $bucket, string $key): ?StoredObject
    {
        return $this->db->transaction(function () use ($bucket, $key) {
            $object = $this->find($bucket, $key);
            if ($object) {
                $this->db->execute(
                    'DELETE FROM files_object WHERE bucket_id = ? AND object_key = ?',
                    [$bucket->id, $key],
                );
            }

            return $object;
        });
    }

    /**
     * Objects of the bucket by key (byte order), as S3 ListObjects.
     *
     * With a delimiter, the keys holding it after the prefix are grouped in
     * "prefixes" (folders): prefix "photos/" and delimiter "/" return
     * photos/a.jpg and the prefix photos/2024/, not photos/2024/b.jpg.
     *
     * @param string $after list the keys after this one (cursor "next" of
     *     the previous page)
     */
    public function list(Bucket $bucket, string $prefix = '', string $delimiter = '', string $after = '', int $limit = 1000): ObjectList
    {
        $objects = [];
        $prefixes = [];
        $count = 0;
        $lastConsumed = null;
        $lastPrefix = null;
        $cursor = $after;

        while (true) {
            $rows = $this->db->fetchAll(
                'SELECT * FROM files_object WHERE bucket_id = ? AND object_key >= ? AND object_key > ?'
                . ' ORDER BY object_key LIMIT ' . self::PAGE,
                [$bucket->id, $prefix, $cursor],
            );

            foreach ($rows as $row) {
                $key = $row['object_key'];
                // Keys sharing a prefix are contiguous: past it, nothing left
                if (!str_starts_with($key, $prefix)) {
                    return new ObjectList($objects, $prefixes, null);
                }

                $commonPrefix = null;
                if ($delimiter !== '') {
                    $position = strpos($key, $delimiter, strlen($prefix));
                    if ($position !== false) {
                        $commonPrefix = substr($key, 0, $position + strlen($delimiter));
                    }
                }

                if ($commonPrefix !== null && $commonPrefix === $lastPrefix) {
                    $lastConsumed = $key;
                    continue;
                }

                if ($count >= $limit) {
                    return new ObjectList($objects, $prefixes, $lastConsumed);
                }

                if ($commonPrefix !== null) {
                    $prefixes[] = $commonPrefix;
                    $lastPrefix = $commonPrefix;
                } else {
                    $objects[] = $this->hydrate($row);
                }
                $count++;
                $lastConsumed = $key;
            }

            if (count($rows) < self::PAGE) {
                return new ObjectList($objects, $prefixes, null);
            }
            $cursor = $rows[count($rows) - 1]['object_key'];
        }
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): StoredObject
    {
        return new StoredObject(
            (int) $row['bucket_id'],
            $row['object_key'],
            $row['storage_path'],
            (int) $row['size'],
            $row['content_type'],
            $row['etag'],
            new \DateTimeImmutable($row['updated_at'], new \DateTimeZone('UTC')),
            $row['encryption_key'] ?? null,
        );
    }
}
