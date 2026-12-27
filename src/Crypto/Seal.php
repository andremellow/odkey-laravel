<?php

namespace Odkey\Laravel\Crypto;

use Odkey\Laravel\Exceptions\RelayError;

/**
 * Seals something so only one iPhone opens it: a one-time P-256 key agrees with the iPhone's box key
 * (ECDH), HKDF-SHA256 makes the AES-256-GCM key, and the request id is bound in. The same seal the Mac
 * uses. Result: base64(one-time public key, 65 bytes | nonce, 12 | ciphertext | tag, 16).
 */
final class Seal
{
    public const ACTION_INFO = 'odkey-action-v1';

    public static function seal(string $plaintext, string $boxPublicKey, string $requestId, string $info): string
    {
        $pem = Signature::pem($boxPublicKey);
        $once = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
        $shared = $pem === null || $once === false ? false : openssl_pkey_derive($pem, $once);
        if ($shared === false) {
            throw new RelayError('odkey: could not seal the request for this iPhone.');
        }

        // OpenSSL exports the public key as SPKI DER; the last 65 bytes are the point itself.
        $spki = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($once)['key']));
        $key = hash_hkdf('sha256', $shared, 32, $info, $requestId);
        $nonce = random_bytes(12);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $requestId, 16);
        if ($ciphertext === false) {
            throw new RelayError('odkey: could not seal the request for this iPhone.');
        }

        return base64_encode(substr($spki, -65).$nonce.$ciphertext.$tag);
    }
}
