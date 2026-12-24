<?php

namespace Odkey\Laravel;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Crypto\Signature;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Relay\RelayClient;
use Odkey\Laravel\Support\Wire;

/**
 * What the app calls: link a person's iPhone, and ask it to approve actions.
 *
 *     Odkey::authorize($user, 'feedback.template.publish', $data, 'Publish "Welcome"');
 *
 * returns when the iPhone approved (a `once` approval is spent right there), and otherwise throws
 * ApprovalRequired (wait, then call it again), ApprovalDenied or NoDeviceLinked.
 */
class Odkey
{
    public const ACTION_LINK = 'odkey.device.link';

    public const ACTION_UNLINK = 'odkey.device.unlink';

    private ?RelayClient $relay = null;

    private ?ServiceKey $key = null;

    /** @param  array<string, mixed>  $config */
    public function __construct(
        private readonly Factory $http,
        private readonly Cache $cache,
        private readonly Encrypter $encrypter,
        private readonly array $config,
    ) {}

    // Identity

    public function serviceId(): string
    {
        $id = $this->config['service']['id'] ?? null;
        if (! is_string($id) || ! str_starts_with($id, 'svc-')) {
            throw new OdkeyNotConfigured('ODKEY_SERVICE_ID is missing. Run php artisan odkey:install.');
        }

        return $id;
    }

    public function key(): ServiceKey
    {
        return $this->key ??= ServiceKey::fromEnv($this->config['service']['key'] ?? null);
    }

    public function relay(): RelayClient
    {
        return $this->relay ??= new RelayClient($this->http, $this->config['relay_url'], $this->serviceId(), $this->key());
    }

    /** Registers (or renames) this app on the relay. Safe to run on every deploy. */
    public function register(): array
    {
        $response = $this->relay()->send('POST', '/v1/services', ['service' => [
            'id' => $this->serviceId(),
            'name' => $this->config['service']['name'],
            'identity_public_key' => $this->key()->publicKey(),
        ]]);

        return $response->successful() ? $response->json() : throw RelayError::from($response);
    }

    /** The opaque id the relay knows this person by. */
    public function subject(Model $owner): string
    {
        $secret = $this->config['subject_secret'] ?: config('app.key');

        return substr(hash_hmac('sha256', $owner->getMorphClass().':'.$owner->getKey(), (string) $secret), 0, 32);
    }

    // Linking

    /** @return Collection<int, OdkeyDevice> */
    public function devices(Model $owner)
    {
        return OdkeyDevice::active()->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())
            ->orderByDesc('linked_at')->get();
    }

    public function hasDevice(Model $owner): bool
    {
        return $this->devices($owner)->isNotEmpty();
    }

    /**
     * A QR for this person to link an iPhone. With an iPhone already linked, that iPhone approves first.
     *
     * @throws ApprovalRequired|ApprovalDenied
     */
    public function startLink(Model $owner): LinkSession
    {
        if (($this->config['require_approval_to_add_device'] ?? true) && $this->hasDevice($owner)) {
            $this->authorize($owner, self::ACTION_LINK, ['subject' => $this->subject($owner)],
                'Link another iPhone to this account', OdkeyApproval::WINDOW, 600);
        }

        $code = Wire::base64Url(random_bytes(18));
        $secret = random_bytes(32);
        $subject = $this->subject($owner);
        $expiresAt = now()->addSeconds(min(300, (int) $this->config['link_ttl']))->startOfSecond();
        $expires = $expiresAt->toIso8601ZuluString();

        $payload = [
            'v' => 1,
            'relay' => rtrim($this->config['relay_url'], '/'),
            'code' => $code,
            'expires_at' => $expires,
            'pair_secret' => base64_encode($secret),
            'subject' => $subject,
            'account' => method_exists($owner, 'odkeyAccountLabel') ? $owner->odkeyAccountLabel() : null,
            'service' => [
                'id' => $this->serviceId(),
                'name' => $this->config['service']['name'],
                'identity_public_key' => $this->key()->publicKey(),
                'link_signature' => $this->key()->sign(Wire::linkTicket($this->serviceId(), $subject, $code, $expires)),
            ],
        ];

        $this->cache->put($this->linkCacheKey($code), $this->encrypter->encrypt([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'secret' => base64_encode($secret),
            'subject' => $subject,
        ]), $expiresAt->copy()->addMinute());

        return new LinkSession($code, 'odkey://service?d='.Wire::base64Url(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $expiresAt);
    }

    /**
     * Checks whether the iPhone scanned the QR. Null while it hasn't (or the code is no longer this
     * person's); the device once it did and its key checks out with the QR's secret.
     */
    public function completeLink(Model $owner, string $code): ?OdkeyDevice
    {
        $sealed = $this->cache->get($this->linkCacheKey($code));
        $pending = $sealed === null ? null : $this->encrypter->decrypt($sealed);
        if (! is_array($pending) || $pending['owner_type'] !== $owner->getMorphClass() || (string) $pending['owner_id'] !== (string) $owner->getKey()) {
            return null;
        }

        $response = $this->relay()->send('GET', '/v1/service-links/by-code/'.rawurlencode($code));
        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw RelayError::from($response);
        }

        $link = $response->json();
        $expected = Wire::linkConfirmation(base64_decode($pending['secret']), $this->serviceId(), $pending['subject'],
            (string) ($link['iphone_id'] ?? ''), (string) ($link['identity_public_key'] ?? ''));

        // The relay can't fake this without the QR's secret: refuse a swapped key.
        if (($link['subject'] ?? null) !== $pending['subject'] || ! Signature::isValidPublicKey($link['identity_public_key'] ?? null)
            || ! hash_equals($expected, (string) ($link['key_confirmation'] ?? ''))) {
            $this->cache->forget($this->linkCacheKey($code));
            $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode((string) ($link['id'] ?? '')));

            throw new RelayError('The iPhone key did not match the link code. Nothing was linked.');
        }

        $this->cache->forget($this->linkCacheKey($code));

        return OdkeyDevice::updateOrCreate(['link_id' => $link['id']], [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'iphone_id' => $link['iphone_id'],
            'name' => $link['iphone_name'] ?? null,
            'public_key' => $link['identity_public_key'],
            'short_code' => Wire::shortCode($this->key()->publicKey(), $link['identity_public_key']),
            'linked_at' => now(),
            'revoked_at' => null,
        ]);
    }

    /**
     * Removes an iPhone. While it is linked, it approves its own removal (a stolen password can't
     * take it off the account); removing it on the iPhone itself needs nothing here.
     *
     * @throws ApprovalRequired|ApprovalDenied
     */
    public function unlink(Model $owner, OdkeyDevice $device): void
    {
        if ($device->owner_type !== $owner->getMorphClass() || (string) $device->owner_id !== (string) $owner->getKey()) {
            throw new NoDeviceLinked;
        }

        $this->authorize($owner, self::ACTION_UNLINK, ['link_id' => $device->link_id],
            'Remove '.($device->name ?: 'this iPhone').' from this account', OdkeyApproval::ONCE, 300);

        $response = $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($device->link_id));
        if (! $response->successful() && $response->status() !== 404) {
            throw RelayError::from($response);
        }
        $device->forceFill(['revoked_at' => now()])->save();
    }

    // Approvals

    /**
     * Returns the approval once the iPhone approved this action (with this data, for `once`).
     *
     * @throws ApprovalRequired the request is waiting on the iPhone: show it and call again
     * @throws ApprovalDenied denied on the iPhone, or expired
     * @throws NoDeviceLinked
     */
    public function authorize(Model $owner, string $action, mixed $payload, string $summary, ?string $policy = null, ?int $ttl = null): OdkeyApproval
    {
        $policy ??= $this->config['policy'];
        $ttl = max(1, min(86_400, $ttl ?? (int) $this->config['ttl']));
        $hash = Wire::payloadHash($payload);

        if ($granted = $this->spend($owner, $action, $hash, $policy)) {
            return $granted;
        }

        $pending = $this->approvals($owner, $action)->where('payload_hash', $hash)->where('policy', $policy)
            ->where('status', OdkeyApproval::PENDING)->latest()->first();

        if ($pending !== null) {
            $this->refresh($pending);
            if ($pending->isUsable()) {
                return $this->spend($owner, $action, $hash, $policy) ?? throw new ApprovalDenied($pending);
            }
            if ($pending->isPending()) {
                throw new ApprovalRequired($pending);
            }
            if ($pending->status === OdkeyApproval::DENIED && $pending->decided_at?->gt(now()->subSeconds(30))) {
                throw new ApprovalDenied($pending);
            }
        }

        throw new ApprovalRequired($this->ask($owner, $action, $hash, $summary, $policy, $ttl));
    }

    /** True when this action can run now (and spends a `once` approval). Never asks the iPhone. */
    public function granted(Model $owner, string $action, mixed $payload, ?string $policy = null): bool
    {
        return $this->spend($owner, $action, Wire::payloadHash($payload), $policy ?? $this->config['policy']) !== null;
    }

    /**
     * Fetches the iPhone's answer, if any, and records it. Safe to call as often as the UI polls.
     *
     * The relay hands an answer out once, so refreshes of one approval run one at a time: a second
     * tab polling meanwhile gets the approval as it is, and never marks it expired after a 404.
     */
    public function refresh(OdkeyApproval $approval): OdkeyApproval
    {
        if ($approval->status !== OdkeyApproval::PENDING) {
            return $approval;
        }

        $store = $this->cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock('odkey:refresh:'.$approval->id, 15) : null;
        if ($lock !== null && ! $lock->get()) {
            return $approval;
        }

        try {
            $approval->refresh();

            return $approval->status === OdkeyApproval::PENDING ? $this->fetchAnswer($approval) : $approval;
        } finally {
            $lock?->release();
        }
    }

    private function fetchAnswer(OdkeyApproval $approval): OdkeyApproval
    {
        $response = $this->relay()->send('GET', '/v1/requests/'.$approval->id.'/response?wait=0');

        if ($response->status() === 204) {
            if ($approval->expires_at->lt(now()->subSeconds(30))) {
                $this->settle($approval, ['status' => OdkeyApproval::EXPIRED, 'decided_at' => now()]);
            }

            return $approval;
        }

        if ($response->status() !== 200) {
            if (in_array($response->status(), [404, 410], true)) {
                $this->settle($approval, ['status' => OdkeyApproval::EXPIRED, 'decided_at' => now()]);
            } else {
                // Still pending: the next refresh asks again. Reported, so an outage is seen.
                report(RelayError::from($response));
            }

            return $approval;
        }

        $answer = $response->json();
        $decision = $answer['decision'] ?? null;
        $ttl = isset($answer['ttl_granted']) ? (int) $answer['ttl_granted'] : null;
        $device = $approval->device;

        $valid = ($answer['request_id'] ?? null) === $approval->id
            && in_array($decision, [OdkeyApproval::APPROVED, OdkeyApproval::DENIED], true)
            && ($decision === OdkeyApproval::DENIED || ($ttl !== null && $ttl >= 1 && $ttl <= $approval->ttl_requested))
            && $device !== null
            && Signature::verify(Wire::response($approval->id, $decision, $decision === OdkeyApproval::APPROVED ? $ttl : null),
                $answer['response_signature'] ?? null, $device->public_key);

        if (! $valid) {
            // Not signed by this person's iPhone for this request: treat as no answer at all.
            report(new RelayError('odkey: an answer for approval '.$approval->id.' did not verify and was ignored.'));
            $this->settle($approval, ['status' => OdkeyApproval::EXPIRED, 'decided_at' => now()]);

            return $approval;
        }

        $this->settle($approval, [
            'status' => $decision,
            'decided_at' => now(),
            'approved_until' => $decision === OdkeyApproval::APPROVED ? now()->addSeconds($ttl) : null,
        ]);

        return $approval;
    }

    /** Records a decision only on an approval that is still pending, then reloads it. */
    private function settle(OdkeyApproval $approval, array $attributes): void
    {
        OdkeyApproval::whereKey($approval->id)->where('status', OdkeyApproval::PENDING)
            ->update($attributes + ['updated_at' => now()]);
        $approval->refresh();
    }

    /** The approval as the UI polls it, only for its owner. */
    public function find(Model $owner, string $id): ?OdkeyApproval
    {
        return OdkeyApproval::whereKey($id)->where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->first();
    }

    private function approvals(Model $owner, string $action)
    {
        return OdkeyApproval::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->where('action', $action);
    }

    /** A usable approval for this action: a `once` one is marked spent in the same statement. */
    private function spend(Model $owner, string $action, string $hash, string $policy): ?OdkeyApproval
    {
        $query = $this->approvals($owner, $action)->where('status', OdkeyApproval::APPROVED)->where('approved_until', '>', now());

        if ($policy === OdkeyApproval::WINDOW) {
            return $query->where('policy', OdkeyApproval::WINDOW)->orderByDesc('approved_until')->first();
        }

        foreach ($query->where('policy', OdkeyApproval::ONCE)->where('payload_hash', $hash)->orderBy('decided_at')->get() as $candidate) {
            $spent = OdkeyApproval::whereKey($candidate->id)->where('status', OdkeyApproval::APPROVED)
                ->update(['status' => OdkeyApproval::CONSUMED, 'consumed_at' => now(), 'updated_at' => now()]);
            if ($spent === 1) {
                return $candidate->refresh();
            }
        }

        return null;
    }

    /** Sends the request to the person's newest linked iPhone. */
    private function ask(Model $owner, string $action, string $hash, string $summary, string $policy, int $ttl): OdkeyApproval
    {
        foreach ($this->devices($owner) as $device) {
            $id = (string) Str::ulid();
            $expiresAt = now()->addSeconds(min(60, (int) $this->config['request_ttl']))->startOfSecond();
            $envelope = [
                'id' => $id,
                'type' => 'action.approve',
                'from' => $this->serviceId(),
                'to' => $device->iphone_id,
                'nonce' => base64_encode(random_bytes(16)),
                'expires_at' => $expiresAt->toIso8601ZuluString(),
                'body' => [
                    'subject' => $this->subject($owner),
                    'action' => $action,
                    'summary' => Str::limit($summary, 497),
                    'account' => method_exists($owner, 'odkeyAccountLabel') ? $owner->odkeyAccountLabel() : null,
                    'payload_hash' => $hash,
                    'policy' => $policy,
                    'ttl_requested' => $ttl,
                ],
            ];
            $envelope['signature'] = $this->key()->sign(Wire::request($envelope));

            $response = $this->relay()->send('POST', '/v1/requests', $envelope);

            if ($response->status() === 422 && $response->json('error') === 'recipient_not_linked') {
                // Removed on the iPhone: forget it here and try the next one.
                $device->forceFill(['revoked_at' => now()])->save();

                continue;
            }
            if ($response->status() !== 201) {
                throw RelayError::from($response);
            }

            return OdkeyApproval::create([
                'id' => $id,
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'device_id' => $device->id,
                'action' => $action,
                'payload_hash' => $hash,
                'summary' => $envelope['body']['summary'],
                'policy' => $policy,
                'ttl_requested' => $ttl,
                'status' => OdkeyApproval::PENDING,
                'expires_at' => Carbon::parse($response->json('expires_at') ?? $expiresAt),
            ])->setRelation('device', $device);
        }

        throw new NoDeviceLinked;
    }

    private function linkCacheKey(string $code): string
    {
        return 'odkey:link:'.hash('sha256', $code);
    }
}
