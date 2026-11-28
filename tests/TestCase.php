<?php

namespace App\Test;

use App\Application;
use App\Db\Database;
use App\Security\AccessKey;
use App\Security\Signer;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Application on SQLite in memory (schema from the migrations) and a
 * temporary storage directory.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected Application $app;
    protected string $storage;

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $config = new Config([
            'paths' => ['migrations' => dirname(__DIR__) . '/db/migrations'],
            'environments' => [
                'default_migration_table' => 'files_phinxlog',
                'default_environment' => 'test',
                'test' => ['adapter' => 'sqlite', 'connection' => $pdo, 'name' => ':memory:'],
            ],
        ]);
        (new Manager($config, new ArrayInput([]), new NullOutput()))->migrate('test');

        $this->storage = sys_get_temp_dir() . '/files-test-' . bin2hex(random_bytes(6));
        $this->app = new Application([
            'base_url' => 'http://files.test',
            'storage' => [
                'path' => $this->storage,
                'max_object_size' => 1024,
                'encryption_key' => base64_encode(random_bytes(32)),
                // Small chunks: several per object
                'encryption_chunk_size' => 16,
            ],
            'security' => ['max_expires' => 3600],
            'http' => ['cors_allowed_origins' => ['*'], 'public_max_age' => 600],
            'debug' => true,
        ], new Database(null, $pdo));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->storage)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->storage);
        }
    }

    /**
     * @param string $path decoded path, e.g. "/bucket/my file.pdf"
     * @param AccessKey|null $key signs the request with headers
     */
    protected function request(
        string $method,
        string $path,
        array $query = [],
        array $headers = [],
        ?string $content = null,
        ?AccessKey $key = null,
    ): Response {
        if ($key !== null) {
            $expires = time() + 300;
            $headers[Signer::KEY] = $key->keyId;
            $headers[Signer::EXPIRES] = (string) $expires;
            $headers[Signer::SIGNATURE] = Signer::sign($key->secret, $method, $path, $query, $key->keyId, $expires);
        }

        return $this->send($method, $this->uri($path, $query), $headers, $content);
    }

    /**
     * Presigned URL (path and query, no host).
     */
    protected function presign(AccessKey $key, string $method, string $path, array $query = [], int $expiresIn = 300): string
    {
        $expires = time() + $expiresIn;
        $query[Signer::KEY] = $key->keyId;
        $query[Signer::EXPIRES] = $expires;
        $query[Signer::SIGNATURE] = Signer::sign($key->secret, $method, $path, $query, $key->keyId, $expires);

        return $this->uri($path, $query);
    }

    protected function send(string $method, string $uri, array $headers = [], ?string $content = null): Response
    {
        $server = ['CONTENT_TYPE' => ''];
        foreach ($headers as $name => $value) {
            $name = strtoupper(str_replace('-', '_', $name));
            if ($name === 'CONTENT_TYPE' || $name === 'CONTENT_LENGTH') {
                $server[$name] = $value;
            } else {
                $server['HTTP_' . $name] = $value;
            }
        }

        return $this->app->kernel()->handle(Request::create($uri, $method, [], [], [], $server, $content));
    }

    protected static function body(Response $response): string
    {
        if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
            ob_start();
            $response->sendContent();

            return (string) ob_get_clean();
        }

        return (string) $response->getContent();
    }

    protected static function json(Response $response): array
    {
        return json_decode(self::body($response), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function storedFiles(): int
    {
        if (!is_dir($this->storage)) {
            return 0;
        }
        $count = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->storage, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() && !str_contains($file->getPathname(), '/.tmp/')) {
                $count++;
            }
        }

        return $count;
    }

    private function uri(string $path, array $query): string
    {
        $uri = 'http://files.test' . Signer::canonicalPath($path);

        return $query ? $uri . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $uri;
    }
}
