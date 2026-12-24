<?php

namespace Odkey\Laravel\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Odkey\Laravel\Crypto\Signature;
use Odkey\Laravel\Support\Wire;

/**
 * Just enough of the relay, and of one iPhone, to run the SDK end to end. Keys are made in memory.
 */
final class FakeRelay
{
    public array $services = [];

    public array $links = [];

    public array $requests = [];

    public array $answers = [];

    public \OpenSSLAsymmetricKey $iphoneKey;

    public string $iphonePublicKey;

    public string $iphoneId = 'iphone-test';

    public ?array $lastQr = null;

    /** Every call fails, as during a relay outage. */
    public bool $down = false;

    public function __construct()
    {
        $this->iphoneKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
        $this->iphonePublicKey = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($this->iphoneKey)['key']);
    }

    public static function install(): self
    {
        $relay = new self;
        Http::fake(fn (Request $request) => $relay->handle($request));

        return $relay;
    }

    public function handle(Request $request): PromiseInterface
    {
        if ($this->down) {
            return Http::response(['error' => 'down'], 503);
        }
        $path = parse_url($request->url(), PHP_URL_PATH);
        $query = parse_url($request->url(), PHP_URL_QUERY);
        $uri = $path.($query ? '?'.$query : '');
        $id = $request->header('X-Odkey-Device')[0] ?? '';
        $body = $request->body();
        $json = json_decode($body, true) ?? [];

        $key = $path === '/v1/services' ? ($json['service']['identity_public_key'] ?? null) : ($this->services[$id]['key'] ?? null);
        $signed = Wire::http($request->method(), $uri, $request->header('X-Odkey-Timestamp')[0] ?? '', $request->header('X-Odkey-Nonce')[0] ?? '', $body);
        if (! Signature::verify($signed, $request->header('X-Odkey-Signature')[0] ?? null, $key)) {
            return Http::response(['error' => 'invalid_signature'], 401);
        }

        return match (true) {
            $request->method() === 'POST' && $path === '/v1/services' => $this->register($json),
            $request->method() === 'GET' && str_starts_with($path, '/v1/service-links/by-code/') => $this->byCode($id, rawurldecode(substr($path, 26))),
            $request->method() === 'DELETE' && str_starts_with($path, '/v1/service-links/') => $this->unlinkLink(substr($path, 18)),
            $request->method() === 'POST' && $path === '/v1/requests' => $this->store($id, $json),
            $request->method() === 'GET' && preg_match('#^/v1/requests/([^/]+)/response$#', $path, $m) === 1 => $this->answer($m[1]),
            default => Http::response(['error' => 'not_found'], 404),
        };
    }

    private function register(array $json): PromiseInterface
    {
        $this->services[$json['service']['id']] = ['name' => $json['service']['name'], 'key' => $json['service']['identity_public_key']];

        return Http::response(['id' => $json['service']['id'], 'name' => $json['service']['name'], 'registered_at' => now()->toIso8601ZuluString()], 201);
    }

    private function byCode(string $serviceId, string $code): PromiseInterface
    {
        foreach ($this->links as $link) {
            if ($link['service_id'] === $serviceId && $link['code'] === $code && ! $link['revoked']) {
                return Http::response($link['wire']);
            }
        }

        return Http::response(['error' => 'not_found'], 404);
    }

    private function unlinkLink(string $id): PromiseInterface
    {
        if (! isset($this->links[$id])) {
            return Http::response(['error' => 'link_not_found'], 404);
        }
        $this->links[$id]['revoked'] = true;

        return Http::response(['id' => $id]);
    }

    private function store(string $serviceId, array $envelope): PromiseInterface
    {
        $linked = collect($this->links)->contains(fn ($l) => ! $l['revoked'] && $l['service_id'] === $serviceId
            && $l['wire']['subject'] === $envelope['body']['subject'] && $l['wire']['iphone_id'] === $envelope['to']);
        if (! $linked) {
            return Http::response(['error' => 'recipient_not_linked'], 422);
        }
        $this->requests[$envelope['id']] = $envelope;

        return Http::response(['id' => $envelope['id'], 'expires_at' => $envelope['expires_at']], 201);
    }

    private function answer(string $id): PromiseInterface
    {
        if (isset($this->answers[$id])) {
            $answer = $this->answers[$id];
            unset($this->answers[$id], $this->requests[$id]);

            return Http::response($answer);
        }

        return isset($this->requests[$id]) ? Http::response(null, 204) : Http::response(['error' => 'not_found'], 404);
    }

    // The iPhone's side.

    /** Scans the QR the way the iPhone does: checks the app's signature, then links. */
    public function scan(string $url, ?string $tamperedKey = null): string
    {
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $qr = json_decode(base64_decode(strtr($query['d'], '-_', '+/')), true);
        $this->lastQr = $qr;
        $service = $qr['service'];

        if (! Signature::verify(Wire::linkTicket($service['id'], $qr['subject'], $qr['code'], $qr['expires_at']), $service['link_signature'], $service['identity_public_key'])) {
            throw new \RuntimeException('bad link signature');
        }

        $id = (string) Str::ulid();
        $this->links[$id] = [
            'service_id' => $service['id'],
            'code' => $qr['code'],
            'revoked' => false,
            'wire' => [
                'id' => $id, 'service_id' => $service['id'], 'iphone_id' => $this->iphoneId, 'subject' => $qr['subject'],
                'iphone_name' => 'Test iPhone',
                // A relay swapping keys sends another key with the iPhone's confirmation.
                'identity_public_key' => $tamperedKey ?? $this->iphonePublicKey,
                'key_confirmation' => Wire::linkConfirmation(base64_decode($qr['pair_secret']), $service['id'], $qr['subject'], $this->iphoneId, $this->iphonePublicKey),
                'linked_at' => now()->toIso8601ZuluString(),
            ],
        ];

        return $id;
    }

    /** Removes the link on the iPhone side. */
    public function unlinkOnPhone(string $linkId): void
    {
        $this->links[$linkId]['revoked'] = true;
    }

    public function decide(string $requestId, string $decision, ?int $ttl = null, ?string $overrideSignature = null): void
    {
        $envelope = $this->requests[$requestId];
        $service = $this->services[$envelope['from']];
        if (! Signature::verify(Wire::request($envelope), $envelope['signature'], $service['key'])) {
            throw new \RuntimeException('bad request signature');
        }

        $ttl = $decision === 'approved' ? ($ttl ?? $envelope['body']['ttl_requested']) : null;
        openssl_sign(Wire::response($requestId, $decision, $ttl), $signature, $this->iphoneKey, OPENSSL_ALGO_SHA256);

        $this->answers[$requestId] = array_filter([
            'request_id' => $requestId, 'decision' => $decision, 'ttl_granted' => $ttl,
            'response_signature' => $overrideSignature ?? base64_encode($signature),
        ], fn ($v) => $v !== null);
    }

    public function latestRequest(): array
    {
        return end($this->requests);
    }
}
