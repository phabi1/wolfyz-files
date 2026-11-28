<?php

namespace App\Test\Http;

use App\Application;
use App\Console\Console;
use App\Storage\Encryption;
use App\Test\TestCase;

class EncryptionTest extends TestCase
{
    private const CONTENT = 'Certificat médical — contenu confidentiel, plusieurs blocs de 16 octets.';

    public function testPrivateObjectsAreEncryptedOnDisk(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $response = $this->request('PUT', '/api/certificat.pdf', [], ['Content-Type' => 'application/pdf'], self::CONTENT, $key);
        $data = self::json($response);
        $this->assertTrue($data['encrypted']);
        $this->assertSame(md5(self::CONTENT), $data['etag']);
        $this->assertSame(strlen(self::CONTENT), $data['size']);

        $object = $this->app->objects()->find($this->app->buckets()->find('api'), 'certificat.pdf');
        $raw = file_get_contents($this->app->objectService()->path($object));
        $this->assertStringNotContainsString('confidentiel', $raw);
        $this->assertStringStartsWith('FENC1', $raw);

        $response = $this->send('GET', $this->presign($key, 'GET', '/api/certificat.pdf'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame((string) strlen(self::CONTENT), $response->headers->get('Content-Length'));
        $this->assertSame('none', $response->headers->get('Accept-Ranges'));
        $this->assertSame(self::CONTENT, self::body($response));
    }

    public function testEmptyAndChunkSizedObjects(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        foreach (['', str_repeat('a', 16), str_repeat('b', 32), str_repeat('c', 33)] as $i => $content) {
            $this->request('PUT', "/api/$i.txt", [], ['Content-Type' => 'text/plain'], $content, $key);
            $this->assertSame($content, self::body($this->request('GET', "/api/$i.txt", [], [], null, $key)), "object $i");
        }
    }

    public function testPublicObjectsStayInClear(): void
    {
        $this->app->buckets()->create('media', true);
        $key = $this->app->keys()->create('site', false, ['media']);
        $this->request('PUT', '/media/a.txt', [], ['Content-Type' => 'text/plain'], 'public content', $key);

        $object = $this->app->objects()->find($this->app->buckets()->find('media'), 'a.txt');
        $this->assertFalse($object->isEncrypted());
        $this->assertSame('public content', file_get_contents($this->app->objectService()->path($object)));
    }

    public function testAlteredContentIsRefused(): void
    {
        $bucket = $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);
        $this->request('PUT', '/api/a.txt', [], ['Content-Type' => 'text/plain'], self::CONTENT, $key);
        $object = $this->app->objects()->find($bucket, 'a.txt');
        $path = $this->app->objectService()->path($object);

        // Truncated at a chunk boundary: the final chunk is missing (chunks of
        // 16 bytes, the final one holds 1 to 16 bytes, + 17 bytes of tag)
        $raw = file_get_contents($path);
        $final = strlen(self::CONTENT) - 16 * intdiv(strlen(self::CONTENT) - 1, 16);
        file_put_contents($path, substr($raw, 0, -($final + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)));
        $this->assertDecryptionFails($object);

        // Altered first chunk: detected before the response starts
        $raw[60] = $raw[60] === 'x' ? 'y' : 'x';
        file_put_contents($path, $raw);
        $response = $this->request('GET', '/api/a.txt', [], [], null, $key);
        $this->assertSame(500, $response->getStatusCode());
    }

    public function testWrongMasterKey(): void
    {
        $bucket = $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);
        $this->request('PUT', '/api/a.txt', [], ['Content-Type' => 'text/plain'], 'x', $key);
        $object = $this->app->objects()->find($bucket, 'a.txt');

        $this->expectExceptionMessage('wrong storage.encryption_key');
        (new Encryption(random_bytes(32)))->unwrap($object->encryptionKey);
    }

    public function testPrivateUploadNeedsAMasterKey(): void
    {
        $app = new Application([
            'storage' => ['path' => $this->storage, 'max_object_size' => 1024],
            'security' => ['max_expires' => 3600],
            'debug' => true,
        ], $this->app->db());
        $bucket = $app->buckets()->create('api', false);

        $this->expectExceptionMessage('storage.encryption_key');
        try {
            $app->objectService()->put($bucket, 'a.txt', self::stream('x'), 'text/plain');
        } finally {
            $this->assertSame(0, $this->storedFiles());
        }
    }

    public function testBucketMadePrivateIsEncryptedByCommand(): void
    {
        $bucket = $this->app->buckets()->create('docs', true);
        $key = $this->app->keys()->create('api', false, ['docs']);
        foreach (['a.txt', 'b/c.txt'] as $name) {
            $this->request('PUT', "/docs/$name", [], ['Content-Type' => 'text/plain'], "content of $name", $key);
        }

        $this->assertSame(0, $this->console(['bucket:visibility', 'docs', 'private']));
        // Readable before the command (stored in clear)
        $this->assertSame('content of a.txt', self::body($this->request('GET', '/docs/a.txt', [], [], null, $key)));

        $this->assertSame(0, $this->console(['bucket:encrypt', 'docs']));
        $this->assertSame(2, $this->storedFiles());
        foreach (['a.txt', 'b/c.txt'] as $name) {
            $object = $this->app->objects()->find($bucket, $name);
            $this->assertTrue($object->isEncrypted());
            $this->assertStringNotContainsString('content', file_get_contents($this->app->objectService()->path($object)));
            $this->assertSame("content of $name", self::body($this->request('GET', "/docs/$name", [], [], null, $key)));
        }

        // Nothing left to do
        $this->assertSame(0, $this->console(['bucket:encrypt', 'docs']));
        $this->assertSame(2, $this->storedFiles());
    }

    private function assertDecryptionFails(\App\Storage\StoredObject $object): void
    {
        try {
            foreach ($this->app->objectService()->readEncrypted($object) as $chunk) {
            }
            $this->fail('The altered content was decrypted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Truncated', $e->getMessage());
        }
    }

    private function console(array $argv): int
    {
        $out = fopen('php://memory', 'w+');

        return (new Console($this->app, $out, $out))->run($argv);
    }

    /**
     * @return resource
     */
    private static function stream(string $content)
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }
}
