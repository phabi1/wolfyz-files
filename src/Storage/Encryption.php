<?php

namespace App\Storage;

/**
 * Envelope encryption of the objects of private buckets.
 *
 * Each object gets its own random data key: the content is encrypted with it
 * (see Filesystem, libsodium secretstream XChaCha20-Poly1305, authenticated
 * chunks), and the data key is stored in the database encrypted with the
 * master key (storage.encryption_key, secretbox XSalsa20-Poly1305).
 *
 * Losing the master key loses the contents of the private buckets.
 */
final class Encryption
{
    private const VERSION = '1';

    public function __construct(private string $masterKey)
    {
        if (strlen($masterKey) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException(sprintf('The master key must be %d bytes long', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        }
    }

    /**
     * @param mixed $value master key encoded in base64, empty: no encryption
     */
    public static function fromParameter(mixed $value): ?self
    {
        if ($value === null || $value === false || $value === '') {
            return null;
        }
        $key = base64_decode((string) $value, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('storage.encryption_key must be 32 bytes encoded in base64 (bin/console encryption:generate-key)');
        }

        return new self($key);
    }

    /**
     * New master key, encoded in base64.
     */
    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    /**
     * @return array{0: string, 1: string} the data key (binary) and its
     *     encrypted form, to store with the object
     */
    public function newDataKey(): array
    {
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return [$key, self::VERSION . ':' . base64_encode($nonce . sodium_crypto_secretbox($key, $nonce, $this->masterKey))];
    }

    /**
     * @param string $wrapped encrypted data key, from newDataKey()
     */
    public function unwrap(string $wrapped): string
    {
        [$version, $encoded] = array_pad(explode(':', $wrapped, 2), 2, '');
        $raw = base64_decode($encoded, true);
        if ($version !== self::VERSION || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Malformed object encryption key');
        }

        $key = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->masterKey,
        );
        if ($key === false) {
            throw new \RuntimeException('Cannot decrypt the key of the object: wrong storage.encryption_key?');
        }

        return $key;
    }
}
