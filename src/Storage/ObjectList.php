<?php

namespace App\Storage;

final class ObjectList
{
    /**
     * @param StoredObject[] $objects
     * @param string[] $prefixes
     * @param string|null $next cursor of the next page, null on the last one
     */
    public function __construct(
        public readonly array $objects,
        public readonly array $prefixes,
        public readonly ?string $next,
    ) {
    }
}
