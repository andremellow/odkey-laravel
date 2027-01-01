<?php

namespace Odkey\Laravel\Tests\Support;

use Odkey\Laravel\Support\Wire;

/** One phone with odkey, and its three keys. They are made in memory. */
final class FakePhone
{
    /** The deciding key: it asks for biometrics, and approves. */
    public \OpenSSLAsymmetricKey $identityKey;

    /** Opens what is sealed for this phone. */
    public \OpenSSLAsymmetricKey $boxKey;

    /** The checking key, which asks for nothing. Null: this phone has none. */
    public ?\OpenSSLAsymmetricKey $callKey = null;

    public int $callKeyIssuedAt = 0;

    /** False: an app too old to open sealed requests. */
    public bool $opensSealed = true;

    /** Seconds the relay gives the person to decide, when less than asked. */
    public ?int $decidesIn = null;

    /** What the relay says about this phone in place of the truth. A null takes the field out. */
    public array $relaySays = [];

    public function __construct(public string $id, public string $name = 'Test iPhone')
    {
        $this->identityKey = self::newKey();
        $this->boxKey = self::newKey();
    }

    public static function newKey(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
    }

    public function publicKey(): string
    {
        return FakeRelay::spki($this->identityKey);
    }

    /** Makes a checking key and gives it to the relay. */
    public function makeCallKey(int $issuedAt): self
    {
        $this->callKey = self::newKey();
        $this->callKeyIssuedAt = $issuedAt;

        return $this;
    }

    public static function sign(string $text, \OpenSSLAsymmetricKey $key): string
    {
        openssl_sign($text, $signature, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    /** @return array<string, mixed> the keys as the relay gives them to a linked app */
    public function keys(): array
    {
        $keys = [];
        if ($this->opensSealed) {
            $box = FakeRelay::spki($this->boxKey);
            $keys += ['box_public_key' => $box, 'box_signature' => self::sign(Wire::box($this->id, $box), $this->identityKey)];
        }
        if ($this->callKey !== null) {
            $key = FakeRelay::spki($this->callKey);
            $text = implode("\n", ['odkey-call-key-v1', $this->id, $key, (string) $this->callKeyIssuedAt]);
            $keys += ['call_public_key' => $key, 'call_key_issued_at' => $this->callKeyIssuedAt, 'call_key_signature' => self::sign($text, $this->identityKey)];
        }

        return array_filter($this->relaySays + $keys, fn ($value) => $value !== null);
    }
}
