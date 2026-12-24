<?php

namespace Odkey\Laravel\Crypto;

use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use OpenSSLAsymmetricKey;

/**
 * This app's P-256 identity. The private key comes from the environment and never leaves the process.
 */
final class ServiceKey
{
    private function __construct(private readonly OpenSSLAsymmetricKey $key) {}

    /** A new key: [the env value (base64 of the PEM), the public key (base64 SPKI DER)]. */
    public static function generate(): array
    {
        $key = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
        openssl_pkey_export($key, $pem);

        return [base64_encode($pem), (new self($key))->publicKey()];
    }

    public static function fromEnv(?string $value): self
    {
        $pem = is_string($value) && $value !== '' ? base64_decode($value, true) : false;
        $key = $pem === false ? false : openssl_pkey_get_private($pem);

        if ($key === false || (openssl_pkey_get_details($key)['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new OdkeyNotConfigured('ODKEY_SERVICE_KEY is missing or is not a P-256 private key. Run php artisan odkey:install.');
        }

        return new self($key);
    }

    /** ECDSA P-256 with SHA-256, DER, base64 (what CryptoKit's derRepresentation reads). */
    public function sign(string $message): string
    {
        openssl_sign($message, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /** SubjectPublicKeyInfo DER, base64. */
    public function publicKey(): string
    {
        return preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($this->key)['key']);
    }
}
