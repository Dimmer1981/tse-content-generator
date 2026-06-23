<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Security;

defined('ABSPATH') || exit;

/**
 * Authenticated symmetric encryption for secrets at rest (API keys, OAuth
 * tokens) using libsodium's XSalsa20-Poly1305 secretbox.
 *
 * The key is derived from WordPress's own salts, so ciphertext is bound to the
 * site and no additional secret has to be managed. Each message uses a fresh
 * random nonce, which is stored alongside the ciphertext.
 */
final class Crypto
{
    private const VERSION = 'v1';

    /**
     * Encrypt a plaintext secret. Returns a versioned, base64-encoded token.
     */
    public static function encrypt(string $plaintext): string
    {
        $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, self::key());
        $token  = self::VERSION . ':' . base64_encode($nonce . $cipher);

        sodium_memzero($plaintext);

        return $token;
    }

    /**
     * Decrypt a token produced by encrypt(). Returns null on any tampering or
     * format error.
     */
    public static function decrypt(string $token): ?string
    {
        $parts = explode(':', $token, 2);
        if (count($parts) !== 2 || $parts[0] !== self::VERSION) {
            return null;
        }

        $decoded = base64_decode($parts[1], true);
        if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $nonce  = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());

        return $plain === false ? null : $plain;
    }

    /**
     * Derive a 32-byte key from the site's authentication salts.
     */
    private static function key(): string
    {
        $material = (defined('AUTH_KEY') ? AUTH_KEY : '')
            . (defined('SECURE_AUTH_SALT') ? SECURE_AUTH_SALT : '');

        return sodium_crypto_generichash($material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
