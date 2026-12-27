<?php

namespace Odkey\Laravel\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Odkey\Laravel\Crypto\Signature;
use Odkey\Laravel\Support\Wire;

/** Just enough of the ODKey Control Center, as in docs/console-contract.md, to run the SDK end to end. */
final class FakeControlCenter
{
    public const URL = 'https://center.test';

    public const SERVICE = 'svc-from-center';

    /** @var array<string, string|null> code => the key that used it */
    public array $codes = [];

    public ?string $key = null;

    public string $name = 'Name from the Control Center';

    public string $status = 'active';

    public ?int $limit = 5;

    public string $relayState = 'applied';

    /** @var array<string, array{state: string, revision: int, link_by: string|null}> by subject */
    public array $people = [];

    /** No connection at all. */
    public bool $down = false;

    /** Does the work and loses the answer. */
    public bool $losesAnswers = false;

    /** An answer to give instead, whatever is asked. */
    public ?array $answers = null;

    /** @var list<Request> */
    public array $calls = [];

    public function __construct(public FakeRelay $relay) {}

    public static function install(): self
    {
        $center = new self(new FakeRelay);
        Http::fake(fn (Request $request) => str_starts_with($request->url(), self::URL)
            ? $center->handle($request) : $center->relay->handle($request));

        return $center;
    }

    public function newCode(): string
    {
        $code = self::SERVICE.'.'.bin2hex(random_bytes(20));
        $this->codes[$code] = null;

        return $code;
    }

    public function used(): int
    {
        return count(array_filter($this->people, fn ($person) => $person['state'] === 'registered'));
    }

    public function handle(Request $request): PromiseInterface
    {
        $this->calls[] = $request;
        if ($this->down) {
            throw new ConnectionException('down');
        }
        if ($this->answers !== null) {
            return Http::response(...$this->answers);
        }
        $answer = $this->answer($request);
        if ($this->losesAnswers) {
            throw new ConnectionException('timeout');
        }

        return Http::response(...$answer);
    }

    /** @return array{0: array<string, mixed>, 1: int} */
    private function answer(Request $request): array
    {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $json = json_decode($request->body(), true) ?? [];
        $header = fn (string $name) => $request->header('X-Odkey-'.$name)[0] ?? '';
        $key = $path === '/v1/connect' ? $json['service']['identity_public_key'] : $this->key;
        $text = Wire::call('center.test', $request->method(), $path, $header('Timestamp'), $header('Nonce'), $request->body());
        if ($header('Device') !== self::SERVICE || ! Signature::verify($text, $header('Signature'), $key)) {
            return [['error' => 'invalid_signature'], 401];
        }

        if ($path === '/v1/connect') {
            return $this->connect($json);
        }
        if ($path === '/v1/service') {
            return [$this->state(), 200];
        }
        $subject = substr($path, strlen('/v1/people/'));

        return $request->method() === 'PUT' ? $this->put($subject, $json)
            : (isset($this->people[$subject]) ? [['person' => $this->person($subject)] + $this->seats(), 200] : [['error' => 'person_not_found'], 404]);
    }

    private function connect(array $json): array
    {
        $key = $json['service']['identity_public_key'];
        if (! array_key_exists($json['code'], $this->codes)) {
            return [['error' => 'code_not_found'], 404];
        }
        if (($this->codes[$json['code']] ?? $key) !== $key) {
            return [['error' => 'code_used'], 409];
        }
        if (! Signature::verify(Wire::registration($json['relay'], $json['service']['id'], $key), $json['registration_proof'], $key)) {
            return [['error' => 'invalid_proof'], 422];
        }
        if (($this->key ?? $key) !== $key) {
            return [['error' => 'key_mismatch'], 409];
        }
        $this->codes[$json['code']] = $this->key = $key;
        $this->relay->services[self::SERVICE] = ['name' => $this->name, 'key' => $key];

        return [$this->state(), 200];
    }

    private function put(string $subject, array $json): array
    {
        $now = $this->people[$subject] ?? null;
        $result = match (true) {
            $json['revision'] > ($now['revision'] ?? 0) => 'applied',
            $json['revision'] < $now['revision'] => 'stale',
            $json['state'] === $now['state'] => 'unchanged',
            default => null,
        };
        if ($result === null) {
            return [['error' => 'revision_conflict', 'revision' => $now['revision']], 409];
        }
        if ($result === 'applied') {
            if ($json['state'] === 'registered' && $this->status === 'suspended') {
                return [['error' => 'service_suspended'], 403];
            }
            if ($json['state'] === 'registered' && ($now['state'] ?? null) !== 'registered' && $this->limit !== null && $this->used() >= $this->limit) {
                return [['error' => 'no_seat'] + $this->seats(), 409];
            }
            $this->people[$subject] = [
                'state' => $json['state'], 'revision' => $json['revision'],
                'link_by' => $json['state'] === 'registered' ? now()->addDays(7)->toIso8601ZuluString() : null,
            ];
        }

        return [['result' => $result, 'person' => $this->person($subject)] + $this->seats(), 200];
    }

    private function person(string $subject): array
    {
        return ['subject' => $subject, 'relay_state' => $this->relayState] + $this->people[$subject];
    }

    private function seats(): array
    {
        return ['seats' => ['limit' => $this->limit, 'used' => $this->used()]];
    }

    private function state(): array
    {
        return ['service' => ['id' => self::SERVICE, 'name' => $this->name, 'status' => $this->status], 'relay_state' => $this->relayState] + $this->seats();
    }
}
