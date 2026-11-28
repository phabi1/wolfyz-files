<?php

namespace App\Http\Controller;

use App\Bucket\Bucket;
use App\Http\ApiException;
use App\Http\Kernel;
use App\Security\AccessKey;
use App\Storage\StoredObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class BucketController extends AbstractController
{
    public function list(?AccessKey $key): Response
    {
        $key = $this->requireKey($key);
        $buckets = array_filter($this->app->buckets()->all(), fn (Bucket $bucket) => $key->canAccess($bucket->name));

        return Kernel::json([
            'buckets' => array_values(array_map(fn (Bucket $bucket) => $bucket->toArray(), $buckets)),
        ]);
    }

    public function listObjects(Request $request, ?AccessKey $key, string $name): Response
    {
        $bucket = $this->findBucket($name);
        $this->requireBucketAccess($key, $bucket);

        $prefix = (string) $request->query->get('prefix', '');
        $delimiter = (string) $request->query->get('delimiter', '');
        $after = (string) $request->query->get('after', '');
        $limit = $request->query->get('limit', '1000');
        if (!ctype_digit((string) $limit) || (int) $limit < 1 || (int) $limit > 1000) {
            throw ApiException::badRequest('InvalidArgument', 'limit must be between 1 and 1000');
        }
        if (strlen($delimiter) > 16) {
            throw ApiException::badRequest('InvalidArgument', 'The delimiter is too long');
        }

        $list = $this->app->objects()->list($bucket, $prefix, $delimiter, $after, (int) $limit);

        return Kernel::json([
            'bucket' => $bucket->name,
            'prefix' => $prefix,
            'delimiter' => $delimiter,
            'objects' => array_map(fn (StoredObject $object) => $object->toArray(), $list->objects),
            'prefixes' => $list->prefixes,
            'truncated' => $list->next !== null,
            'next' => $list->next,
        ]);
    }

    /**
     * Body (JSON, optional): {"visibility": "public" | "private"}.
     * Creates the bucket (private by default) or changes its visibility.
     */
    public function put(Request $request, ?AccessKey $key, string $name): Response
    {
        $this->requireAdmin($key);

        $visibility = null;
        if ($request->getContent() !== '') {
            try {
                $payload = $request->toArray();
            } catch (\Throwable) {
                throw ApiException::badRequest('MalformedJSON', 'The body must be a JSON object');
            }
            $visibility = $payload['visibility'] ?? null;
            if ($visibility !== null && $visibility !== 'public' && $visibility !== 'private') {
                throw ApiException::badRequest('InvalidArgument', 'visibility must be "public" or "private"');
            }
        }

        $buckets = $this->app->buckets();
        $bucket = $buckets->find($name);
        if ($bucket === null) {
            $bucket = $buckets->create($name, $visibility === 'public');

            return Kernel::json(['success' => true, 'bucket' => $bucket->toArray()], 201);
        }

        if ($visibility !== null && $visibility !== $bucket->visibility()) {
            $bucket = $buckets->setPublic($bucket, $visibility === 'public');
        }

        return Kernel::json(['success' => true, 'bucket' => $bucket->toArray()]);
    }

    public function delete(?AccessKey $key, string $name): Response
    {
        $this->requireAdmin($key);
        $bucket = $this->findBucket($name);

        if ($this->app->objects()->hasObjects($bucket)) {
            throw new ApiException(409, 'BucketNotEmpty', 'Delete the objects of the bucket first');
        }
        $this->app->buckets()->delete($bucket);

        return Kernel::json(['success' => true]);
    }
}
