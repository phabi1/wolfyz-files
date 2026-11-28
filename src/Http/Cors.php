<?php

namespace App\Http;

use App\Security\Signer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browsers upload to and download from presigned URLs directly. No cookie is
 * used (the signature is the credential), so any origin can be allowed.
 */
final class Cors
{
    private const METHODS = 'GET, HEAD, PUT, DELETE, OPTIONS';
    private const HEADERS = [
        'Content-Type',
        'Range',
        'If-Match',
        'If-None-Match',
        'If-Modified-Since',
        Signer::KEY,
        Signer::EXPIRES,
        Signer::SIGNATURE,
    ];
    private const EXPOSED = 'ETag, Content-Length, Content-Range, Content-Disposition, Accept-Ranges, Last-Modified';

    /**
     * @param string[] $allowedOrigins "*" allows every origin
     */
    public function __construct(private array $allowedOrigins)
    {
    }

    public function preflight(Request $request): Response
    {
        $response = new Response('', 204);
        $response->headers->set('Access-Control-Allow-Methods', self::METHODS);
        $response->headers->set('Access-Control-Allow-Headers', implode(', ', self::HEADERS));
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }

    public function apply(Request $request, Response $response): void
    {
        if (in_array('*', $this->allowedOrigins, true)) {
            $response->headers->set('Access-Control-Allow-Origin', '*');
        } else {
            $origin = $request->headers->get('Origin');
            if ($origin !== null && in_array($origin, $this->allowedOrigins, true)) {
                $response->headers->set('Access-Control-Allow-Origin', $origin);
            }
            $response->setVary('Origin', false);
        }
        $response->headers->set('Access-Control-Expose-Headers', self::EXPOSED);
    }
}
