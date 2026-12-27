<?php

namespace Odkey\Laravel\Relay;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Support\Wire;

/**
 * Calls to the relay, every one signed with this app's identity.
 */
class RelayClient
{
    public const CLIENT = 'laravel/0.3.0';

    public function __construct(
        private readonly Factory $http,
        private readonly string $baseUrl,
        private readonly string $serviceId,
        private readonly ServiceKey $key,
    ) {}

    /** @throws RelayError when there is no answer */
    public function send(string $method, string $path, ?array $json = null): Response
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->sendRaw($method, $path, $body);
    }

    /** @throws RelayError when there is no answer */
    public function sendRaw(string $method, string $path, string $body): Response
    {
        $timestamp = (string) time();
        $nonce = Wire::base64Url(random_bytes(18));

        try {
            return $this->http
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Odkey-Device' => $this->serviceId,
                    'X-Odkey-Timestamp' => $timestamp,
                    'X-Odkey-Nonce' => $nonce,
                    'X-Odkey-Signature' => $this->key->sign(Wire::http($method, $path, $timestamp, $nonce, $body)),
                    'X-Odkey-Client' => self::CLIENT,
                ])
                ->timeout(15)
            // Signed for this address: nowhere else has a use for it.
                ->withoutRedirecting()
                ->withBody($body, 'application/json')
                ->send($method, rtrim($this->baseUrl, '/').$path);
        } catch (ConnectionException $e) {
            throw new RelayError('The odkey relay did not answer.', previous: $e);
        }
    }
}
