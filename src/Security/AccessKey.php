<?php

namespace App\Security;

final class AccessKey
{
    /**
     * @param string[] $buckets bucket names the key reaches, "*" for all
     */
    public function __construct(
        public readonly int $id,
        public readonly string $keyId,
        public readonly string $secret,
        public readonly string $name,
        public readonly bool $admin,
        public readonly array $buckets,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * Read, write and list the objects of the bucket.
     */
    public function canAccess(string $bucket): bool
    {
        return $this->admin || in_array('*', $this->buckets, true) || in_array($bucket, $this->buckets, true);
    }

    /**
     * Create, update and delete buckets.
     */
    public function canManageBuckets(): bool
    {
        return $this->admin;
    }
}
