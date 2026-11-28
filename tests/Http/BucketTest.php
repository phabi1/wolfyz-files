<?php

namespace App\Test\Http;

use App\Test\TestCase;

class BucketTest extends TestCase
{
    public function testAdminCreatesAndUpdatesBuckets(): void
    {
        $admin = $this->app->keys()->create('admin', true, []);

        $response = $this->request('PUT', '/photos', [], ['Content-Type' => 'application/json'], '{"visibility":"public"}', $admin);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('public', self::json($response)['bucket']['visibility']);

        $response = $this->request('PUT', '/photos', [], ['Content-Type' => 'application/json'], '{"visibility":"private"}', $admin);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($this->app->buckets()->find('photos')->public);

        $response = $this->request('PUT', '/documents', [], [], null, $admin);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('private', self::json($response)['bucket']['visibility']);

        $response = $this->request('GET', '/', [], [], null, $admin);
        $this->assertSame(['documents', 'photos'], array_column(self::json($response)['buckets'], 'name'));
    }

    public function testOnlyAdminKeysManageBuckets(): void
    {
        $key = $this->app->keys()->create('api', false, ['*']);

        $this->assertSame(403, $this->request('PUT', '/photos', [], [], null, $key)->getStatusCode());
        $this->assertSame(403, $this->request('PUT', '/photos')->getStatusCode());
        $this->assertNull($this->app->buckets()->find('photos'));
    }

    public function testInvalidBucketName(): void
    {
        $admin = $this->app->keys()->create('admin', true, []);
        $response = $this->request('PUT', '/Bad_Name', [], [], null, $admin);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('InvalidBucketName', self::json($response)['error']['code']);
    }

    public function testKeysOnlySeeTheirBuckets(): void
    {
        $this->app->buckets()->create('one', false);
        $this->app->buckets()->create('two', false);
        $key = $this->app->keys()->create('api', false, ['two']);

        $response = $this->request('GET', '/', [], [], null, $key);
        $this->assertSame(['two'], array_column(self::json($response)['buckets'], 'name'));
        $this->assertSame(403, $this->request('GET', '/one', [], [], null, $key)->getStatusCode());
    }

    public function testDeleteOnlyEmptyBuckets(): void
    {
        $admin = $this->app->keys()->create('admin', true, []);
        $this->app->buckets()->create('photos', false);
        $this->request('PUT', '/photos/a.txt', [], ['Content-Type' => 'text/plain'], 'a', $admin);

        $response = $this->request('DELETE', '/photos', [], [], null, $admin);
        $this->assertSame(409, $response->getStatusCode());

        $this->request('DELETE', '/photos/a.txt', [], [], null, $admin);
        $this->assertSame(200, $this->request('DELETE', '/photos', [], [], null, $admin)->getStatusCode());
        $this->assertNull($this->app->buckets()->find('photos'));
    }

    public function testListObjects(): void
    {
        $bucket = $this->app->buckets()->create('docs', false);
        $key = $this->app->keys()->create('api', false, ['docs']);
        foreach (['a.txt', 'b/1.txt', 'b/2.txt', 'b/c/3.txt', 'c.txt', 'd/4.txt'] as $name) {
            $this->app->objectService()->put($bucket, $name, self::stream('x'), 'text/plain');
        }

        $list = self::json($this->request('GET', '/docs', [], [], null, $key));
        $this->assertSame(['a.txt', 'b/1.txt', 'b/2.txt', 'b/c/3.txt', 'c.txt', 'd/4.txt'], array_column($list['objects'], 'key'));
        $this->assertFalse($list['truncated']);

        $list = self::json($this->request('GET', '/docs', ['delimiter' => '/'], [], null, $key));
        $this->assertSame(['a.txt', 'c.txt'], array_column($list['objects'], 'key'));
        $this->assertSame(['b/', 'd/'], $list['prefixes']);

        $list = self::json($this->request('GET', '/docs', ['prefix' => 'b/', 'delimiter' => '/'], [], null, $key));
        $this->assertSame(['b/1.txt', 'b/2.txt'], array_column($list['objects'], 'key'));
        $this->assertSame(['b/c/'], $list['prefixes']);

        // Pages of two entries, folders included
        $seen = [];
        $after = '';
        do {
            $query = ['delimiter' => '/', 'limit' => '2'] + ($after !== '' ? ['after' => $after] : []);
            $list = self::json($this->request('GET', '/docs', $query, [], null, $key));
            $seen = array_merge($seen, array_column($list['objects'], 'key'), $list['prefixes']);
            $after = (string) $list['next'];
        } while ($list['truncated']);
        sort($seen);
        $this->assertSame(['a.txt', 'b/', 'c.txt', 'd/'], $seen);
    }

    public function testCorsPreflight(): void
    {
        $response = $this->send('OPTIONS', 'http://files.test/docs/a.pdf', [
            'Origin' => 'https://club.example.com',
            'Access-Control-Request-Method' => 'PUT',
        ]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('PUT', $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('Content-Type', $response->headers->get('Access-Control-Allow-Headers'));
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
