<?php

namespace App\Bucket;

use App\Db\Database;

final class BucketRepository
{
    public function __construct(private Database $db)
    {
    }

    public function find(string $name): ?Bucket
    {
        $row = $this->db->fetchOne('SELECT * FROM files_bucket WHERE name = ?', [$name]);

        return $row ? $this->hydrate($row) : null;
    }

    /**
     * @return Bucket[]
     */
    public function all(): array
    {
        return array_map(
            fn (array $row) => $this->hydrate($row),
            $this->db->fetchAll('SELECT * FROM files_bucket ORDER BY name'),
        );
    }

    public function create(string $name, bool $public): Bucket
    {
        $this->db->execute(
            'INSERT INTO files_bucket (name, public, created_at) VALUES (?, ?, ?)',
            [$name, $public ? 1 : 0, Database::now()],
        );

        return $this->find($name);
    }

    public function setPublic(Bucket $bucket, bool $public): Bucket
    {
        $this->db->execute('UPDATE files_bucket SET public = ? WHERE id = ?', [$public ? 1 : 0, $bucket->id]);

        return $this->find($bucket->name);
    }

    public function delete(Bucket $bucket): void
    {
        $this->db->execute('DELETE FROM files_bucket WHERE id = ?', [$bucket->id]);
    }

    /**
     * Bucket names: 3 to 63 characters, lowercase letters, digits and "-",
     * starting and ending with a letter or a digit.
     */
    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $name);
    }

    /**
     * @param array<string, mixed> $row database row
     */
    private function hydrate(array $row): Bucket
    {
        return new Bucket(
            (int) $row['id'],
            $row['name'],
            (bool) $row['public'],
            new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')),
        );
    }
}
