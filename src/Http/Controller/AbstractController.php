<?php

namespace App\Http\Controller;

use App\Application;
use App\Bucket\Bucket;
use App\Http\ApiException;
use App\Security\AccessKey;

abstract class AbstractController
{
    public function __construct(protected Application $app)
    {
    }

    protected function findBucket(string $name): Bucket
    {
        return $this->app->buckets()->find($name) ?? throw ApiException::noSuchBucket($name);
    }

    protected function requireKey(?AccessKey $key): AccessKey
    {
        return $key ?? throw ApiException::accessDenied('This request must be signed');
    }

    protected function requireBucketAccess(?AccessKey $key, Bucket $bucket): AccessKey
    {
        $key = $this->requireKey($key);
        if (!$key->canAccess($bucket->name)) {
            throw ApiException::accessDenied(sprintf('The key does not reach the bucket "%s"', $bucket->name));
        }

        return $key;
    }

    protected function requireAdmin(?AccessKey $key): AccessKey
    {
        $key = $this->requireKey($key);
        if (!$key->canManageBuckets()) {
            throw ApiException::accessDenied('Only admin keys manage buckets');
        }

        return $key;
    }
}
