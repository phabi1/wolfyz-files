<?php

namespace App\Security;

use App\Http\ApiException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Finds the access key of a signed request (headers or presigned URL).
 */
final class Authenticator
{
    /**
     * @param int $maxExpires longest accepted lifetime of a signature, in seconds
     */
    public function __construct(
        private AccessKeyRepository $keys,
        private int $maxExpires,
        private ?\Closure $clock = null,
    ) {
    }

    /**
     * @return AccessKey|null null when the request is not signed (anonymous)
     *
     * @throws ApiException when the signature is present but not valid
     */
    public function authenticate(Request $request): ?AccessKey
    {
        $query = $request->query->all();
        $inQuery = array_key_exists(Signer::SIGNATURE, $query)
            || array_key_exists(Signer::KEY, $query)
            || array_key_exists(Signer::EXPIRES, $query);

        if ($inQuery) {
            $keyId = $query[Signer::KEY] ?? null;
            $expires = $query[Signer::EXPIRES] ?? null;
            $signature = $query[Signer::SIGNATURE] ?? null;
        } else {
            $keyId = $request->headers->get(Signer::KEY);
            $expires = $request->headers->get(Signer::EXPIRES);
            $signature = $request->headers->get(Signer::SIGNATURE);
        }

        if ($keyId === null && $expires === null && $signature === null) {
            return null;
        }

        if (!is_string($keyId) || !is_string($expires) || !is_string($signature) || $keyId === '' || $signature === '') {
            throw ApiException::accessDenied(sprintf(
                'Signed requests need %s, %s and %s',
                Signer::KEY,
                Signer::EXPIRES,
                Signer::SIGNATURE,
            ));
        }

        if (!ctype_digit($expires)) {
            throw ApiException::accessDenied(Signer::EXPIRES . ' must be a Unix timestamp');
        }

        $now = $this->now();
        $expiresAt = (int) $expires;
        if ($expiresAt < $now) {
            throw new ApiException(403, 'RequestExpired', 'The request has expired');
        }
        if ($expiresAt > $now + $this->maxExpires) {
            throw new ApiException(403, 'ExpiresTooFar', sprintf('A signature lasts at most %d seconds', $this->maxExpires));
        }

        $key = $this->keys->findByKeyId($keyId);
        if ($key === null) {
            throw new ApiException(403, 'InvalidAccessKeyId', 'Unknown access key');
        }

        try {
            $expected = Signer::sign(
                $key->secret,
                $request->getMethod(),
                rawurldecode($request->getPathInfo()),
                $query,
                $keyId,
                $expiresAt,
            );
        } catch (\InvalidArgumentException $e) {
            throw ApiException::badRequest('InvalidQuery', $e->getMessage());
        }

        if (!hash_equals($expected, strtolower($signature))) {
            throw new ApiException(403, 'SignatureDoesNotMatch', 'The signature does not match');
        }

        return $key;
    }

    private function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }
}
