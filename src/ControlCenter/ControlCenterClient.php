<?php

namespace Odkey\Laravel\ControlCenter;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\ControlCenterError;
use Odkey\Laravel\Relay\RelayClient;
use Odkey\Laravel\Support\Wire;

/**
 * Calls to the ODKey Control Center, signed with this app's identity over a text that names the Control Center
 * (docs/console-contract.md). There is no API key.
 */
class ControlCenterClient
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $baseUrl,
        private readonly string $serviceId,
        private readonly ServiceKey $key,
    ) {}

    /** @throws ControlCenterError when there is no answer */
    public function send(string $method, string $path, #[\SensitiveParameter] ?array $json = null): Response
    {
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();
        $nonce = Wire::base64Url(random_bytes(18));

        try {
            return $this->http
                ->withHeaders([
                    'Accept' => 'application/json',
                    'X-Odkey-Device' => $this->serviceId,
                    'X-Odkey-Timestamp' => $timestamp,
                    'X-Odkey-Nonce' => $nonce,
                    'X-Odkey-Signature' => $this->key->sign(Wire::call(Wire::audience($this->baseUrl), $method, $path, $timestamp, $nonce, $body)),
                    'X-Odkey-Client' => RelayClient::CLIENT,
                ])
                ->timeout(10)
                // The install code is in a body: it goes to the configured address and nowhere else.
                ->withoutRedirecting()
                ->withBody($body, 'application/json')
                ->send($method, rtrim($this->baseUrl, '/').$path);
        } catch (ConnectionException $e) {
            throw new ControlCenterError('The ODKey Control Center did not answer.', 'no_answer', previous: $e);
        }
    }
}
