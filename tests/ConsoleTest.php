<?php

namespace App\Test;

use App\Console\Console;

class ConsoleTest extends TestCase
{
    public function testKeyBucketsKeepsTheCredentials(): void
    {
        $key = $this->app->keys()->create('api', false, ['api']);

        [$code, $output] = $this->console(['key:buckets', 'api', '--bucket=api', '--bucket=media']);

        $this->assertSame(0, $code, $output);
        $updated = $this->app->keys()->findByName('api');
        $this->assertSame(['api', 'media'], $updated->buckets);
        $this->assertSame($key->keyId, $updated->keyId);
        $this->assertSame($key->secret, $updated->secret);
        $this->assertTrue($updated->canAccess('media'));
    }

    public function testKeyBucketsNeedsABucket(): void
    {
        $this->app->keys()->create('api', false, ['api']);

        [$code] = $this->console(['key:buckets', 'api']);

        $this->assertSame(1, $code);
        $this->assertSame(['api'], $this->app->keys()->findByName('api')->buckets);
    }

    public function testKeyBucketsRejectsInvalidNames(): void
    {
        $this->app->keys()->create('api', false, ['api']);

        [$code] = $this->console(['key:buckets', 'api', '--bucket=Bad_Name']);

        $this->assertSame(1, $code);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function console(array $argv): array
    {
        $out = fopen('php://memory', 'w+');
        $code = (new Console($this->app, $out, $out))->run($argv);
        rewind($out);

        return [$code, (string) stream_get_contents($out)];
    }
}
