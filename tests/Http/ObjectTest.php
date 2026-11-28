<?php

namespace App\Test\Http;

use App\Security\Signer;
use App\Test\TestCase;

class ObjectTest extends TestCase
{
    public function testPublicBucketIsReadableWithoutSignature(): void
    {
        $this->app->buckets()->create('media', true);
        $key = $this->app->keys()->create('site', false, ['media']);

        $response = $this->request('PUT', '/media/logos/logo.png', [], ['Content-Type' => 'image/png'], 'PNGDATA', $key);
        $this->assertSame(200, $response->getStatusCode());
        $data = self::json($response);
        $this->assertSame('logos/logo.png', $data['uri']);
        $this->assertSame('http://files.test/media/logos/logo.png', $data['url']);
        $this->assertSame(md5('PNGDATA'), $data['etag']);

        $response = $this->request('GET', '/media/logos/logo.png');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('PNGDATA', self::body($response));
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=600', $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));

        // Writing still needs a signature
        $this->assertSame(403, $this->request('PUT', '/media/x.png', [], ['Content-Type' => 'image/png'], 'x')->getStatusCode());
        $this->assertSame(403, $this->request('DELETE', '/media/logos/logo.png')->getStatusCode());
        // Listing too
        $this->assertSame(403, $this->request('GET', '/media')->getStatusCode());
    }

    public function testPrivateBucketNeedsSignature(): void
    {
        $this->app->buckets()->create('private-docs', false);
        $key = $this->app->keys()->create('api', false, ['private-docs']);
        $this->request('PUT', '/private-docs/a.pdf', [], ['Content-Type' => 'application/pdf'], '%PDF', $key);

        $response = $this->request('GET', '/private-docs/a.pdf');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('AccessDenied', self::json($response)['error']['code']);

        $response = $this->send('GET', $this->presign($key, 'GET', '/private-docs/a.pdf'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('%PDF', self::body($response));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        // A presigned GET also answers HEAD
        $response = $this->send('HEAD', $this->presign($key, 'GET', '/private-docs/a.pdf'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('4', $response->headers->get('Content-Length'));
    }

    public function testPresignedUploadAndDeleteFromABrowser(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $url = $this->presign($key, 'PUT', '/api/membership/certificat médical.pdf', ['content-type' => 'application/pdf']);

        $response = $this->send('PUT', $url, ['Content-Type' => 'image/png'], 'x');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('ContentTypeMismatch', self::json($response)['error']['code']);

        $response = $this->send('PUT', $url, ['Content-Type' => 'application/pdf', 'Origin' => 'https://club.test'], '%PDF-1.7');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => true, 'uri' => 'membership/certificat médical.pdf'], array_intersect_key(self::json($response), ['success' => 1, 'uri' => 1]));
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertArrayNotHasKey('url', self::json($response));

        $response = $this->send('GET', $this->presign($key, 'GET', '/api/membership/certificat médical.pdf', ['download' => '1']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            "attachment; filename=\"certificat m_dical.pdf\"; filename*=utf-8''certificat%20m%C3%A9dical.pdf",
            $response->headers->get('Content-Disposition'),
        );

        // The upload URL does not allow deleting
        $this->assertSame(403, $this->send('DELETE', $url)->getStatusCode());

        $response = $this->send('DELETE', $this->presign($key, 'DELETE', '/api/membership/certificat médical.pdf'));
        $this->assertSame(['success' => true, 'deleted' => true], self::json($response));
        $this->assertSame(404, $this->send('GET', $this->presign($key, 'GET', '/api/membership/certificat médical.pdf'))->getStatusCode());
        $this->assertSame(0, $this->storedFiles());
    }

    public function testRejectedSignatures(): void
    {
        $this->app->buckets()->create('api', false);
        $this->app->buckets()->create('other', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $response = $this->send('GET', $this->presign($key, 'GET', '/api/a.txt', [], -10));
        $this->assertSame('RequestExpired', self::json($response)['error']['code']);

        $response = $this->send('GET', $this->presign($key, 'GET', '/api/a.txt', [], 7200));
        $this->assertSame('ExpiresTooFar', self::json($response)['error']['code']);

        $url = str_replace('/api/a.txt', '/api/b.txt', $this->presign($key, 'GET', '/api/a.txt'));
        $response = $this->send('GET', $url);
        $this->assertSame('SignatureDoesNotMatch', self::json($response)['error']['code']);

        $response = $this->send('GET', $this->presign($key, 'GET', '/api/a.txt') . '&download=1');
        $this->assertSame('SignatureDoesNotMatch', self::json($response)['error']['code']);

        $response = $this->send('PUT', $this->presign($key, 'PUT', '/other/a.txt'), ['Content-Type' => 'text/plain'], 'x');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('AccessDenied', self::json($response)['error']['code']);

        $this->app->keys()->delete($key);
        $response = $this->send('GET', $this->presign($key, 'GET', '/api/a.txt'));
        $this->assertSame('InvalidAccessKeyId', self::json($response)['error']['code']);
    }

    public function testOverwriteReplacesTheContent(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $this->request('PUT', '/api/a.txt', [], ['Content-Type' => 'text/plain'], 'one', $key);
        $this->request('PUT', '/api/a.txt', [], ['Content-Type' => 'text/plain'], 'two', $key);

        $this->assertSame('two', self::body($this->request('GET', '/api/a.txt', [], [], null, $key)));
        $this->assertSame(1, $this->storedFiles());
    }

    public function testConditionalAndRangeRequests(): void
    {
        $this->app->buckets()->create('media', true);
        $key = $this->app->keys()->create('site', false, ['media']);
        $this->request('PUT', '/media/a.txt', [], ['Content-Type' => 'text/plain'], '0123456789', $key);

        $etag = $this->request('GET', '/media/a.txt')->headers->get('ETag');
        $this->assertSame('"' . md5('0123456789') . '"', $etag);
        $this->assertSame(304, $this->request('GET', '/media/a.txt', [], ['If-None-Match' => $etag])->getStatusCode());

        $response = $this->request('GET', '/media/a.txt', [], ['Range' => 'bytes=2-4']);
        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('234', self::body($response));
    }

    public function testActiveContentIsDownloaded(): void
    {
        $this->app->buckets()->create('media', true);
        $key = $this->app->keys()->create('site', false, ['media']);
        $this->request('PUT', '/media/page.html', [], ['Content-Type' => 'text/html'], '<script>alert(1)</script>', $key);

        $response = $this->request('GET', '/media/page.html');
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testContentTypeIsGuessedWhenMissing(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $response = $this->request('PUT', '/api/photo.jpg', [], [], 'jpeg', $key);
        $this->assertSame('image/jpeg', self::json($response)['content_type']);
    }

    public function testTooLargeAndInvalidKeys(): void
    {
        $this->app->buckets()->create('api', false);
        $key = $this->app->keys()->create('api', false, ['api']);

        $response = $this->request('PUT', '/api/big.bin', [], ['Content-Type' => 'application/octet-stream'], str_repeat('x', 1025), $key);
        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame(0, $this->storedFiles());

        $response = $this->request('PUT', '/api/a/../b.txt', [], ['Content-Type' => 'text/plain'], 'x', $key);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('InvalidKey', self::json($response)['error']['code']);
    }

    public function testMissingObjectsAndBuckets(): void
    {
        $this->app->buckets()->create('media', true);

        $this->assertSame('NoSuchKey', self::json($this->request('GET', '/media/nope.txt'))['error']['code']);
        $this->assertSame('NoSuchBucket', self::json($this->request('GET', '/nope/a.txt'))['error']['code']);
    }

    public function testIncompleteSignature(): void
    {
        $this->app->buckets()->create('media', true);

        $response = $this->send('GET', 'http://files.test/media/a.txt?' . Signer::KEY . '=FKX');
        $this->assertSame(403, $response->getStatusCode());
    }
}
