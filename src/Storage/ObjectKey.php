<?php

namespace App\Storage;

/**
 * Object keys: UTF-8, at most 512 characters, segments separated by "/".
 * No empty, "." or ".." segment, no control character, no backslash.
 *
 * Keys never become file paths (contents are stored under random names),
 * the rules only keep keys usable in URLs and file names on download.
 */
final class ObjectKey
{
    public const MAX_LENGTH = 512;

    public static function validate(string $key): ?string
    {
        if ($key === '') {
            return 'The key is empty';
        }
        if (!preg_match('//u', $key)) {
            return 'The key must be UTF-8';
        }
        if (preg_match_all('/./us', $key) > self::MAX_LENGTH) {
            return sprintf('The key is longer than %d characters', self::MAX_LENGTH);
        }
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $key)) {
            return 'The key contains a control character or a backslash';
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return 'The key contains an empty, "." or ".." segment';
            }
        }

        return null;
    }

    public static function isValid(string $key): bool
    {
        return self::validate($key) === null;
    }

    /**
     * URL path of the key: each segment encoded, "/" kept.
     */
    public static function encode(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }
}
