<?php

namespace Odkey\Laravel\Crypto;

/**
 * Checks signatures made by an iPhone's identity key (P-256, SPKI DER in base64).
 */
final class Signature
{
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function isValidPublicKey(?string $base64Der): bool
    {
        return self::pem($base64Der) !== null;
    }

    public static function verify(string $message, ?string $base64Signature, ?string $base64PublicKey): bool
    {
        $pem = self::pem($base64PublicKey);
        $signature = is_string($base64Signature) ? base64_decode($base64Signature, true) : false;
        if ($pem === null || $signature === false || $signature === '') {
            return false;
        }

        return openssl_verify($message, $signature, $pem, OPENSSL_ALGO_SHA256) === 1;
    }

    /** The key as PEM, or null when it isn't a P-256 public key. */
    public static function pem(?string $base64Der): ?string
    {
        $der = is_string($base64Der) ? base64_decode($base64Der, true) : false;
        if ($der === false || strlen($der) !== 91 || ! str_starts_with(bin2hex($der), self::P256_SPKI_PREFIX)) {
            return null;
        }

        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";

        return openssl_pkey_get_public($pem) === false ? null : $pem;
    }
}
