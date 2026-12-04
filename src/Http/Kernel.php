<?php

namespace App\Http;

use App\Application;
use App\Bucket\BucketRepository;
use App\Http\Controller\BucketController;
use App\Http\Controller\ObjectController;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes (path style, as S3):
 *
 *   GET    /                    buckets reached by the key
 *   GET    /{bucket}            objects of the bucket (?prefix, delimiter, after, limit)
 *   PUT    /{bucket}            create the bucket, or change its visibility (admin key)
 *   DELETE /{bucket}            delete the bucket, when empty (admin key)
 *   GET    /{bucket}/{key}      object content (HEAD: metadata only)
 *   PUT    /{bucket}/{key}      upload the object (body: raw content)
 *   DELETE /{bucket}/{key}      delete the object
 *
 * Everything needs a signed request (headers or presigned URL), except
 * reading the objects of a public bucket.
 */
final class Kernel
{
    public function __construct(private Application $app)
    {
    }

    public function run(): void
    {
        $this->handle(Request::createFromGlobals())->send();
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $request->getMethod() === 'OPTIONS'
                ? $this->app->cors()->preflight($request)
                : $this->dispatch($request);
        } catch (ApiException $e) {
            $response = self::error($e->getStatus(), $e->getErrorCode(), $e->getMessage());
            $response->headers->add($e->getHeaders());
        } catch (BadRequestException $e) {
            $response = self::error(400, 'BadRequest', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[files] ' . $e);
            $response = self::error(500, 'InternalError', $this->app->debug() ? $e->getMessage() : 'Internal error');
        }

        $this->app->cors()->apply($request, $response);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->prepare($request);

        return $response;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $response;
    }

    public static function error(int $status, string $code, string $message): JsonResponse
    {
        return self::json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function dispatch(Request $request): Response
    {
        $key = $this->app->authenticator()->authenticate($request);
        $method = $request->getMethod();
        $path = ltrim(rawurldecode($request->getPathInfo()), '/');

        $buckets = new BucketController($this->app);
        if ($path === '') {
            return match ($method) {
                'GET', 'HEAD' => $buckets->list($key),
                default => throw ApiException::methodNotAllowed(['GET', 'HEAD', 'OPTIONS']),
            };
        }

        [$bucketName, $objectKey] = array_pad(explode('/', $path, 2), 2, '');
        if (!BucketRepository::isValidName($bucketName)) {
            throw ApiException::badRequest('InvalidBucketName', 'Bucket names are 3 to 63 characters among a-z, 0-9 and "-"');
        }

        if ($objectKey === '') {
            return match ($method) {
                'GET', 'HEAD' => $buckets->listObjects($request, $key, $bucketName),
                'PUT' => $buckets->put($request, $key, $bucketName),
                'DELETE' => $buckets->delete($key, $bucketName),
                default => throw ApiException::methodNotAllowed(['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS']),
            };
        }

        $objects = new ObjectController($this->app);

        return match ($method) {
            'GET', 'HEAD' => $objects->get($request, $key, $bucketName, $objectKey),
            'PUT' => $objects->put($request, $key, $bucketName, $objectKey),
            'DELETE' => $objects->delete($key, $bucketName, $objectKey),
            default => throw ApiException::methodNotAllowed(['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS']),
        };
    }
}
