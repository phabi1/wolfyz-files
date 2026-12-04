<?php

namespace App\Security;

use App\Db\Database;

final class AccessKeyRepository
{
    public function __construct(private Database $db)
    {
    }

    public function findByKeyId(string $keyId): ?AccessKey
    {
        $row = $this->db->fetchOne('SELECT * FROM files_access_key WHERE key_id = ?', [$keyId]);

        return $row ? $this->hydrate($row) : null;
    }

    public function findByName(string $name): ?AccessKey
    {
        $row = $this->db->fetchOne('SELECT * FROM files_access_key WHERE name = ?', [$name]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return AccessKey[]
     */
    public function all(): array
    {
        return array_map(
            fn (array $row) => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM files_access_key ORDER BY name'),
        );
    }

    /**
     * @param string[] $buckets
     */
    public function create(string $name, bool $admin, array $buckets, ?string $keyId = null, ?string $secret = null): AccessKey
    {
        $keyId ??= self::generateKeyId();
        $secret ??= self::generateSecret();

        if (!preg_match('/^[A-Za-z0-9_-]{8,32}$/', $keyId)) {
            throw new \InvalidArgumentException('The key id must be 8 to 32 characters among A-Z, a-z, 0-9, "_" and "-"');
        }
        if (strlen($secret) < 20 || strlen($secret) > 128) {
            throw new \InvalidArgumentException('The secret must be 20 to 128 characters long');
        }

        $buckets = array_values(array_unique($buckets));
        $this->db->execute(
            'INSERT INTO files_access_key (key_id, secret, name, admin, buckets, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$keyId, $secret, $name, $admin ? 1 : 0, json_encode($buckets), Database::now()],
        );

        return $this->findByKeyId($keyId);
    }

    /**
     * Replaces the buckets the key reaches (key id and secret unchanged).
     *
     * @param string[] $buckets
     */
    public function setBuckets(AccessKey $key, array $buckets): AccessKey
    {
        $this->db->execute(
            'UPDATE files_access_key SET buckets = ? WHERE id = ?',
            [json_encode(array_values(array_unique($buckets))), $key->id],
        );

        return $this->findByKeyId($key->keyId);
    }

    public function delete(AccessKey $key): void
    {
        $this->db->execute('DELETE FROM files_access_key WHERE id = ?', [$key->id]);
    }

    public static function generateKeyId(): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $id = 'FK';
        for ($i = 0; $i < 18; $i++) {
            $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $id;
    }

    public static function generateSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): AccessKey
    {
        $buckets = json_decode((string) ($row['buckets'] ?? '[]'), true);

        return new AccessKey(
            (int) $row['id'],
            $row['key_id'],
            $row['secret'],
            $row['name'],
            (bool) $row['admin'],
            is_array($buckets) ? $buckets : [],
            new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
        );
    }
}
