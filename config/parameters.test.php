<?php

// Used by phinx.php only: the tests build their parameters in
// tests/TestCase.php (SQLite in memory, temporary storage).

return [
    'base_url' => 'http://files.test',
    'db' => [
        'host' => getenv('DB_HOST') ?: 'localhost',
        'port' => getenv('DB_PORT') ?: 3306,
        'username' => getenv('DB_USERNAME') ?: '',
        'password' => getenv('DB_PASSWORD') ?: '',
        'name' => getenv('DB_NAME') ?: 'files_test',
    ],
    'storage' => [
        'path' => sys_get_temp_dir() . '/files-test',
        'encryption_key' => base64_encode(str_repeat('k', 32)),
        'max_object_size' => 1024 * 1024,
    ],
    'security' => [
        'max_expires' => 7 * 24 * 3600,
    ],
    'http' => [
        'cors_allowed_origins' => ['*'],
        'public_max_age' => 3600,
    ],
    'debug' => true,
];
