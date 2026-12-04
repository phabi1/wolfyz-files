<?php

namespace App;

use App\Bucket\Bucket;
use App\Bucket\BucketRepository;
use App\Db\Database;
use App\Http\Cors;
use App\Http\Kernel;
use App\Security\AccessKeyRepository;
use App\Security\Authenticator;
use App\Storage\Encryption;
use App\Storage\Filesystem;
use App\Storage\ObjectKey;
use App\Storage\ObjectRepository;
use App\Storage\ObjectService;

/**
 * Parameters and services (created on first use).
 */
final class Application
{
    /** @var array<string, object> */
    private array $services = [];

    /**
     * @param array<string, mixed> $parameters content of config/parameters.<env>.php
     */
    public function __construct(private array $parameters, ?Database $db = null)
    {
        if ($db) {
            $this->services[Database::class] = $db;
        }
    }

    public static function fromEnvironment(string $env): self
    {
        $file = APP_DIR . '/config/parameters.' . $env . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Missing configuration file ' . $file);
        }

        return new self(require $file);
    }

    public function parameter(string $path, mixed $default = null): mixed
    {
        $value = $this->parameters;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }

        return $value;
    }

    public function debug(): bool
    {
        return (bool) $this->parameter('debug', false);
    }

    public function publicMaxAge(): int
    {
        return (int) $this->parameter('http.public_max_age', 3600);
    }

    /**
     * Public URL of an object (meaningful for public buckets).
     */
    public function objectUrl(Bucket $bucket, string $key): string
    {
        return rtrim((string) $this->parameter('base_url', ''), '/') . '/' . $bucket->name . '/' . ObjectKey::encode($key);
    }

    public function db(): Database
    {
        return $this->services[Database::class] ??= Database::fromParameters($this->parameter('db', []));
    }

    public function buckets(): BucketRepository
    {
        return $this->services[BucketRepository::class] ??= new BucketRepository($this->db());
    }

    public function keys(): AccessKeyRepository
    {
        return $this->services[AccessKeyRepository::class] ??= new AccessKeyRepository($this->db());
    }

    public function objects(): ObjectRepository
    {
        return $this->services[ObjectRepository::class] ??= new ObjectRepository($this->db());
    }

    public function objectService(): ObjectService
    {
        return $this->services[ObjectService::class] ??= new ObjectService(
            $this->objects(),
            new Filesystem(
                rtrim((string) $this->parameter('storage.path', APP_DIR . '/storage'), '/'),
                (int) $this->parameter('storage.encryption_chunk_size', 65536),
            ),
            (int) $this->parameter('storage.max_object_size', 100 * 1024 * 1024),
            Encryption::fromParameter($this->parameter('storage.encryption_key')),
        );
    }

    public function authenticator(): Authenticator
    {
        return $this->services[Authenticator::class] ??= new Authenticator(
            $this->keys(),
            (int) $this->parameter('security.max_expires', 7 * 24 * 3600),
        );
    }

    public function cors(): Cors
    {
        return $this->services[Cors::class] ??= new Cors((array) $this->parameter('http.cors_allowed_origins', ['*']));
    }

    public function kernel(): Kernel
    {
        return $this->services[Kernel::class] ??= new Kernel($this);
    }
}
