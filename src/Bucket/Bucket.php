<?php

namespace App\Bucket;

final class Bucket
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly bool $public,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    public function visibility(): string
    {
        return $this->public ? 'public' : 'private';
    }

    /**
     * @return array{name: string, visibility: string, created_at: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'visibility' => $this->visibility(),
            'created_at' => $this->createdAt->format(DATE_ATOM),
        ];
    }
}
