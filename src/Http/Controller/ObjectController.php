<?php

namespace App\Http\Controller;

use App\Bucket\Bucket;
use App\Http\ApiException;
use App\Http\Kernel;
use App\Security\AccessKey;
use App\Storage\Filesystem;
use App\Storage\ObjectKey;
use App\Storage\ObjectService;
use App\Storage\StoredObject;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ObjectController extends AbstractController
{
    /**
     * Types a browser would run as a page (scripts on the domain of the
     * service): always downloaded, never displayed.
     */
    private const ACTIVE_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
    ];

    /**
     * Objects of a public bucket: anyone. Private bucket: signed request or
     * presigned URL of a key reaching the bucket.
     *
     * Query: download=1 (or filename=<name>) sends the object as an
     * attachment.
     */
    public function get(Request $request, ?AccessKey $key, string $bucketName, string $objectKey): Response
    {
        $this->assertValidKey($objectKey);
        $bucket = $this->findBucket($bucketName);
        if (!$bucket->public || $key !== null) {
            $this->requireBucketAccess($key, $bucket);
        }

        $object = $this->app->objects()->find($bucket, $objectKey) ?? throw ApiException::noSuchKey($objectKey);
        $path = $this->app->objectService()->path($object);
        if (!is_file($path)) {
            error_log(sprintf('[files] Content of %s/%s missing: %s', $bucket->name, $object->key, $path));
            throw ApiException::noSuchKey($objectKey);
        }

        $notModified = new Response();
        $this->setCacheHeaders($notModified, $bucket, $object);
        if ($notModified->isNotModified($request)) {
            return $notModified;
        }

        $response = $object->isEncrypted()
            ? $this->decryptedResponse($request, $object)
            : new BinaryFileResponse($path, 200, [], $bucket->public, null, false, false);
        $response->headers->set('Content-Type', $object->contentType);
        $this->setCacheHeaders($response, $bucket, $object);

        $filename = $request->query->get('filename');
        $download = $request->query->has('download') || $filename !== null
            || in_array(ObjectService::mediaType($object->contentType), self::ACTIVE_TYPES, true);
        $filename = self::sanitizeFilename((string) $filename) ?: self::sanitizeFilename(basename($object->key)) ?: 'file';
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            $download ? ResponseHeaderBag::DISPOSITION_ATTACHMENT : ResponseHeaderBag::DISPOSITION_INLINE,
            $filename,
            self::asciiFilename($filename),
        ));

        return $response;
    }

    /**
     * Body: the raw content. Content-Type header: type of the object (guessed
     * when missing). A presigned URL holding "content-type" only accepts that
     * type.
     */
    public function put(Request $request, ?AccessKey $key, string $bucketName, string $objectKey): Response
    {
        $this->assertValidKey($objectKey);
        $bucket = $this->findBucket($bucketName);
        $this->requireBucketAccess($key, $bucket);

        $contentType = $request->headers->get('Content-Type');
        $contentType = $contentType === null || trim($contentType) === '' ? null : trim($contentType);

        $expectedType = $request->query->get('content-type');
        if ($expectedType !== null
            && ($contentType === null || ObjectService::mediaType($contentType) !== ObjectService::mediaType((string) $expectedType))
        ) {
            throw new ApiException(403, 'ContentTypeMismatch', sprintf('This URL only accepts Content-Type: %s', $expectedType));
        }

        $service = $this->app->objectService();
        $length = $request->headers->get('Content-Length');
        if ($length !== null && ctype_digit($length) && (int) $length > $service->maxSize()) {
            throw Filesystem::tooLarge($service->maxSize());
        }

        $object = $service->put($bucket, $objectKey, $request->getContent(true), $contentType);

        $data = ['success' => true, 'bucket' => $bucket->name, 'uri' => $object->key] + $object->toArray();
        if ($bucket->public) {
            $data['url'] = $this->app->objectUrl($bucket, $object->key);
        }
        $response = Kernel::json($data);
        $response->setEtag($object->etag);

        return $response;
    }

    /**
     * Always succeeds when the key reaches the bucket, as S3; "deleted" tells
     * whether the object existed.
     */
    public function delete(?AccessKey $key, string $bucketName, string $objectKey): Response
    {
        $this->assertValidKey($objectKey);
        $bucket = $this->findBucket($bucketName);
        $this->requireBucketAccess($key, $bucket);

        $deleted = $this->app->objectService()->delete($bucket, $objectKey);

        return Kernel::json(['success' => true, 'deleted' => $deleted]);
    }

    /**
     * Encrypted content, decrypted while sent. No Range support: the chunks
     * are decrypted from the start.
     */
    private function decryptedResponse(Request $request, StoredObject $object): Response
    {
        if ($request->isMethod('HEAD')) {
            $response = new Response();
        } else {
            $chunks = $this->app->objectService()->readEncrypted($object);
            $response = new StreamedResponse(static function () use ($chunks, $object): void {
                try {
                    while ($chunks->valid()) {
                        echo $chunks->current();
                        flush();
                        $chunks->next();
                    }
                } catch (\RuntimeException $e) {
                    // Headers already sent: the client gets a short body
                    error_log(sprintf('[files] Cannot decrypt %s: %s', $object->key, $e->getMessage()));
                }
            });
        }
        $response->headers->set('Content-Length', (string) $object->size);
        $response->headers->set('Accept-Ranges', 'none');

        return $response;
    }

    private function assertValidKey(string $objectKey): void
    {
        $error = ObjectKey::validate($objectKey);
        if ($error !== null) {
            throw ApiException::badRequest('InvalidKey', $error);
        }
    }

    private function setCacheHeaders(Response $response, Bucket $bucket, StoredObject $object): void
    {
        $response->setEtag($object->etag);
        $response->setLastModified($object->updatedAt);
        if ($bucket->public) {
            $response->setPublic();
            $response->setMaxAge($this->app->publicMaxAge());
        } else {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
    }

    private static function sanitizeFilename(string $filename): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $filename) ?? '');
    }

    private static function asciiFilename(string $filename): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]|[%"]/u', '_', $filename) ?? '';

        return $ascii === '' ? 'file' : $ascii;
    }
}
