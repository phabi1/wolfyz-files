<?php

return [
    // Public URL of this service, used to build the URL of public objects
    'base_url' => getenv('BASE_URL') ?: 'http://localhost',
    'db' => [
        'host' => getenv('DB_HOST'),
        'port' => getenv('DB_PORT'),
        'username' => getenv('DB_USERNAME'),
        'password' => getenv('DB_PASSWORD'),
        'name' => getenv('DB_NAME'),
    ],
    'storage' => [
        // Object contents. Outside public/, never served directly by Apache.
        'path' => APP_DIR . '/storage',
        // Master key of the encryption of private buckets (32 bytes, base64:
        // bin/console encryption:generate-key). Never change or lose it:
        // the private objects could no longer be read.
        'encryption_key' => getenv('FILES_ENCRYPTION_KEY') ?: null,
        // Largest object accepted, in bytes
        'max_object_size' => 100 * 1024 * 1024,
    ],
    'security' => [
        // Longest lifetime of a presigned URL, in seconds
        'max_expires' => 7 * 24 * 3600,
    ],
    'http' => [
        // Origins allowed to call the service from a browser (presigned
        // uploads); '*' allows any origin (no cookies are used)
        'cors_allowed_origins' => ['*'],
        // Cache-Control max-age of the objects of public buckets
        'public_max_age' => 3600,
    ],
    'debug' => true,
];
