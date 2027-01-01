<?php

namespace Odkey\Laravel\Relay;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Support\Wire;
use Throwable;

/**
 * Calls to the relay, every one signed with this app's identity.
 */
class RelayClient
{
    public const CLIENT = 'laravel/0.3.0';

    /** Seconds a call takes at most. */
    private const TIMEOUT = 15;

    /** And calls sent together: with all the rest of a check, under 15. */
    private const TIMEOUT_TOGETHER = 14.5;

    public function __construct(
        private readonly Factory $http,
        private readonly string $baseUrl,
        private readonly string $serviceId,
        private readonly ServiceKey $key,
    ) {}

    /** @throws RelayError when there is no answer */
    public function send(string $method, string $path, ?array $json = null, float $timeout = self::TIMEOUT): Response
    {
        return $this->sendRaw($method, $path, $this->body($json), $timeout);
    }

    /** @throws RelayError when there is no answer */
    public function sendRaw(string $method, string $path, string $body, float $timeout = self::TIMEOUT): Response
    {
        try {
            return $this->signed($this->http->createPendingRequest(), $method, $path, $body, $timeout)->send($method, $this->url($path));
        } catch (ConnectionException $e) {
            throw $this->noAnswer($e);
        }
    }

    /**
     * Sends all the calls at once, so they take no longer than one. A call with no answer doesn't stop the
     * others: its RelayError comes in the place of its answer.
     *
     * @param  array<array-key, array{0: string, 1: string, 2?: array<string, mixed>}>  $calls  method, path and JSON
     * @return array<array-key, Response|RelayError> by the keys of the calls
     */
    public function sendMany(array $calls, float $timeout = self::TIMEOUT_TOGETHER): array
    {
        $answers = $calls === [] ? [] : $this->http->pool(function (Pool $pool) use ($calls, $timeout) {
            foreach ($calls as $key => $call) {
                [$method, $path] = $call;
                $this->signed($pool->as((string) $key), $method, $path, $this->body($call[2] ?? null), $timeout)->send($method, $this->url($path));
            }
        });

        return array_map(fn (Response|Throwable $answer) => $answer instanceof Response ? $answer : $this->noAnswer($answer), $answers);
    }

    private function signed(PendingRequest $request, string $method, string $path, string $body, float $timeout): PendingRequest
    {
        $timestamp = (string) time();
        $nonce = Wire::base64Url(random_bytes(18));

        return $request
            ->withHeaders([
                'Accept' => 'application/json',
                'X-Odkey-Device' => $this->serviceId,
                'X-Odkey-Timestamp' => $timestamp,
                'X-Odkey-Nonce' => $nonce,
                'X-Odkey-Signature' => $this->key->sign(Wire::http($method, $path, $timestamp, $nonce, $body)),
                'X-Odkey-Client' => self::CLIENT,
            ])
            ->timeout($timeout)
            // Signed for this address: nowhere else has a use for it.
            ->withoutRedirecting()
            ->withBody($body, 'application/json');
    }

    private function body(?array $json): string
    {
        return $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function url(string $path): string
    {
        return rtrim($this->baseUrl, '/').$path;
    }

    private function noAnswer(Throwable $e): RelayError
    {
        return new RelayError('The odkey relay did not answer.', previous: $e);
    }
}
