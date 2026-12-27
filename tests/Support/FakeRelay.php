<?php

namespace Odkey\Laravel\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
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

    /** The iPhone's box key. */
    public \OpenSSLAsymmetricKey $boxKey;

    /** False: an iPhone whose odkey app is too old to open sealed requests. */
    public bool $opensSealed = true;

    /** A box key the relay swapped in, or null. */
    public ?string $swappedBox = null;

    public string $iphoneId = 'iphone-test';

    public ?array $lastQr = null;

    /** Every call fails, as during a relay outage. */
    public bool $down = false;

    /** What comes instead of the relay: 'nothing' (off, or hanging) or 'page' (a 200 from something in between). */
    public ?string $instead = null;

    /** The 403 of a managed service: service_suspended or person_not_allowed. Unlinking always works. */
    public ?string $refuses = null;

    public function __construct()
    {
        $this->iphoneKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
        $this->iphonePublicKey = self::spki($this->iphoneKey);
        $this->boxKey = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
    }

    /** What the relay says about the iPhone's box key. */
    private function box(): array
    {
        if (! $this->opensSealed) {
            return [];
        }
        $box = self::spki($this->boxKey);
        openssl_sign(Wire::box($this->iphoneId, $box), $signature, $this->iphoneKey, OPENSSL_ALGO_SHA256);

        return ['box_public_key' => $this->swappedBox ?? $box, 'box_signature' => base64_encode($signature)];
    }

    public static function spki(\OpenSSLAsymmetricKey $key): string
    {
        return preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
    }

    /** Opens a sealed request the way the iPhone does. */
    public function open(array $envelope): array
    {
        $blob = base64_decode($envelope['body']['sealed_details'], true);
        $once = base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').substr($blob, 0, 65));
        $shared = openssl_pkey_derive("-----BEGIN PUBLIC KEY-----\n".chunk_split($once, 64, "\n")."-----END PUBLIC KEY-----\n", $this->boxKey);
        $key = hash_hkdf('sha256', $shared, 32, 'odkey-action-v1', $envelope['id']);
        $plain = openssl_decrypt(substr($blob, 77, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 65, 12), substr($blob, -16), $envelope['id']);

        return json_decode($plain, true, flags: JSON_THROW_ON_ERROR) + ['size' => strlen($plain)];
    }

    public static function install(): self
    {
        $relay = new self;
        Http::fake(fn (Request $request) => $relay->handle($request));

        return $relay;
    }

    public function handle(Request $request): PromiseInterface
    {
        if ($this->instead !== null) {
            return $this->instead === 'page' ? Http::response('<html>Sign in to this network</html>')
                : throw new ConnectionException('Connection refused');
        }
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

        if ($this->refuses !== null && $request->method() !== 'DELETE') {
            return Http::response(['error' => $this->refuses], 403);
        }

        return match (true) {
            $request->method() === 'POST' && $path === '/v1/services' => $this->register($json),
            $request->method() === 'GET' && str_starts_with($path, '/v1/service-links/by-code/') => $this->byCode($id, rawurldecode(substr($path, 26))),
            $request->method() === 'GET' && $path === '/v1/service-links' => Http::response(['links' => array_values(array_map(
                fn ($l) => $l['wire'] + $this->box(), array_filter($this->links, fn ($l) => ! $l['revoked'] && $l['service_id'] === $id)))]),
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
                return Http::response($link['wire'] + $this->box());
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

    /**
     * `$answeredTo`: the person answered this for another app and the relay passes it on as ours.
     * `$oldAnswer`: the same, with the text that doesn't name the app.
     */
    public function decide(string $requestId, string $decision, ?int $ttl = null, ?string $overrideSignature = null, ?string $answeredTo = null, bool $oldAnswer = false): void
    {
        $envelope = $this->requests[$requestId];
        $service = $this->services[$envelope['from']];
        if (! Signature::verify(Wire::request($envelope), $envelope['signature'], $service['key'])) {
            throw new \RuntimeException('bad request signature');
        }

        $ttl = $decision === 'approved' ? ($ttl ?? $envelope['body']['ttl_requested']) : null;
        $sealed = $envelope['body']['sealed_details'] ?? null;
        $text = $sealed === null || $oldAnswer
            ? Wire::response($requestId, $decision, $ttl)
            : Wire::actionAnswer($requestId, $answeredTo ?? $envelope['from'], hash('sha256', $sealed), $decision, $ttl);
        openssl_sign($text, $signature, $this->iphoneKey, OPENSSL_ALGO_SHA256);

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
