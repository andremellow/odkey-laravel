<?php

namespace Odkey\Laravel;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Odkey\Laravel\Concerns\ManagesPeople;
use Odkey\Laravel\Crypto\Seal;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Crypto\Signature;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Models\OdkeyPerson;
use Odkey\Laravel\Relay\RelayClient;
use Odkey\Laravel\Support\Wire;

/**
 * What the app calls: link a person's iPhone, and ask it to approve actions.
 *
 *     Odkey::authorize($user, 'feedback.template.publish', $data, 'Publish "Welcome"');
 *
 * returns when the iPhone approved (a `once` approval is spent right there), and otherwise throws
 * ApprovalRequired (wait, then call it again), ApprovalDenied, NoDeviceLinked or AccessBlocked.
 */
class Odkey
{
    use ManagesPeople;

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
        $id = $this->identity()->service_id ?? $this->config['service']['id'] ?? null;
        if (! is_string($id) || ! str_starts_with($id, 'svc-')) {
            throw new OdkeyNotConfigured('ODKEY_SERVICE_ID is missing. Run php artisan odkey:install.');
        }

        return $id;
    }

    public function key(): ServiceKey
    {
        return $this->key ??= ($identity = $this->identity()) === null
            ? ServiceKey::fromEnv($this->config['service']['key'] ?? null)
            : $this->identityKey($identity);
    }

    /** The name the phone shows. The ODKey Control Center decides it for an app installed from there. */
    public function serviceName(): string
    {
        return $this->identity()->name ?? $this->config['service']['name'];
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
            'name' => $this->serviceName(),
            'identity_public_key' => $this->key()->publicKey(),
        ]]);

        return $response->successful() ? $response->json() : throw RelayError::from($response);
    }

    /** The opaque id the relay knows this person by. */
    public function subject(Model $owner): string
    {
        return $this->subjectOf($owner->getMorphClass(), $owner->getKey());
    }

    private function subjectOf(string $ownerType, int|string $ownerId): string
    {
        $secret = $this->config['subject_secret'] ?: null;
        if ($secret === null && ($identity = $this->identity()) !== null) {
            $secret = $this->identitySecret($identity, 'subject_secret');
        }
        $secret ??= config('app.key');

        return substr(hash_hmac('sha256', $ownerType.':'.$ownerId, (string) $secret), 0, 32);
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
     * @throws ApprovalRequired|ApprovalDenied|AccessBlocked
     */
    public function startLink(Model $owner): LinkSession
    {
        $this->ensureCanLink($owner);
        if (($this->config['require_approval_to_add_device'] ?? true) && $this->hasDevice($owner)) {
            try {
                $this->approve($owner, self::ACTION_LINK, ['subject' => $this->subject($owner)],
                    'Link another iPhone to this account', OdkeyApproval::WINDOW, 600);
            } catch (NoDeviceLinked $e) {
                // The account was removed on every iPhone it had, and this app just found out: this is a first one again.
                if ($this->hasDevice($owner)) {
                    throw $e;
                }
            }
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
                'name' => $this->serviceName(),
                'identity_public_key' => $this->key()->publicKey(),
                'link_signature' => $this->key()->sign(Wire::linkTicket($this->serviceId(), $subject, $code, $expires)),
            ],
        ];

        $this->cache->put($this->linkCacheKey($code), $this->encrypter->encrypt([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'secret' => base64_encode($secret),
            'subject' => $subject,
            'epoch' => $this->isConnected() ? $this->person($owner)?->link_epoch : null,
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
            throw $this->relayFailure($response);
        }

        $link = $response->json();
        // A page of a proxy or of a network that wants a sign-in. The code stays, and the next poll asks again.
        if (! is_array($link) || ! is_string($link['id'] ?? null)) {
            throw new RelayError('Something that is not the odkey relay answered for it.');
        }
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

        $attributes = [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'iphone_id' => $link['iphone_id'],
            'name' => $link['iphone_name'] ?? null,
            'public_key' => $link['identity_public_key'],
            'box_public_key' => $this->verifiedBox($link, $link['iphone_id'], $link['identity_public_key']),
            'short_code' => Wire::shortCode($this->key()->publicKey(), $link['identity_public_key']),
            'linked_at' => now(),
            'revoked_at' => null,
        ];
        if (! $this->isConnected()) {
            return OdkeyDevice::updateOrCreate(['link_id' => $link['id']], $attributes);
        }

        return $this->linkRegistered($owner, $link['id'], $attributes, $pending['epoch'] ?? null);
    }

    /** Stores the phone only if the person wasn't cancelled, nor their phones cut, since the QR was shown. */
    private function linkRegistered(Model $owner, string $linkId, array $attributes, ?int $epoch): ?OdkeyDevice
    {
        $device = DB::connection((new OdkeyPerson)->getConnectionName())->transaction(function () use ($owner, $linkId, $attributes, $epoch) {
            $person = OdkeyPerson::whereKey($this->person($owner)?->id)->lockForUpdate()->first();
            if ($person === null || ! $person->isRegistered() || $person->link_epoch !== $epoch) {
                return null;
            }
            $person->update(['link_by' => null]);

            return OdkeyDevice::updateOrCreate(['link_id' => $linkId], $attributes);
        });
        if ($device === null) {
            $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($linkId));

            throw new AccessBlocked(AccessBlocked::NOT_REGISTERED);
        }

        return $device;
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

        $this->approve($owner, self::ACTION_UNLINK, ['link_id' => $device->link_id],
            'Remove '.($device->name ?: 'this iPhone').' from this account', OdkeyApproval::ONCE, 300);

        $response = $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($device->link_id));
        if (! $response->successful() && $response->status() !== 404) {
            throw RelayError::from($response);
        }
        $this->revoke($device);
    }

    /** Forgets an iPhone and ends every approval it gave or still had waiting. */
    private function revoke(OdkeyDevice $device): void
    {
        $device->forceFill(['revoked_at' => now()])->save();
        OdkeyApproval::where('device_id', $device->id)
            ->whereIn('status', [OdkeyApproval::PENDING, OdkeyApproval::APPROVED])
            ->update(['status' => OdkeyApproval::EXPIRED, 'updated_at' => now()]);
    }

    // Approvals

    /**
     * Returns the approval once the iPhone approved this action (with this data, for `once`).
     *
     * For someone an administrator released with stopRequiring() it returns at once, with one that was
     * never stored (`not_required`).
     *
     * @throws ApprovalRequired the request is waiting on the iPhone: show it and call again
     * @throws ApprovalDenied denied on the iPhone, or expired
     * @throws NoDeviceLinked
     * @throws AccessBlocked cancelled, or refused by the relay: asking again doesn't help
     */
    public function authorize(Model $owner, string $action, mixed $payload, string $summary, ?string $policy = null, ?int $ttl = null): OdkeyApproval
    {
        if ($this->isReleased($owner)) {
            return new OdkeyApproval([
                'owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'action' => $action, 'summary' => $summary,
                'policy' => $policy ?? $this->config['policy'], 'status' => OdkeyApproval::NOT_REQUIRED, 'expires_at' => now(),
            ]);
        }

        return $this->approve($owner, $action, $payload, $summary, $policy, $ttl);
    }

    /** authorize() for everyone: nobody passes without a phone. */
    private function approve(Model $owner, string $action, mixed $payload, string $summary, ?string $policy = null, ?int $ttl = null): OdkeyApproval
    {
        $policy ??= $this->config['policy'];
        $ttl = max(1, min(86_400, $ttl ?? (int) $this->config['ttl']));
        $hash = Wire::payloadHash($payload);

        if ($granted = $this->spend($owner, $action, $hash, $policy)) {
            return $granted;
        }

        // More than one only when presses crossed; the iPhone shows them all, and any of them counts.
        $waiting = $denied = null;
        foreach ($this->waiting($owner, $action, $hash, $policy)->get() as $pending) {
            $this->refresh($pending);
            if ($pending->isUsable()) {
                return $this->spend($owner, $action, $hash, $policy) ?? throw new ApprovalDenied($pending);
            }
            if ($pending->isPending()) {
                $waiting ??= $pending;
            } elseif ($pending->status === OdkeyApproval::DENIED && $pending->decided_at?->gt(now()->subSeconds(30))) {
                $denied ??= $pending;
            }
        }
        if ($denied !== null) {
            throw new ApprovalDenied($denied);
        }
        if ($waiting !== null) {
            throw new ApprovalRequired($waiting);
        }

        return $this->askOnce($owner, $action, $hash, $summary, $policy, $ttl);
    }

    /** The requests still waiting for this action with this data, newest first. */
    private function waiting(Model $owner, string $action, string $hash, string $policy)
    {
        return $this->approvals($owner, $action)->where('payload_hash', $hash)->where('policy', $policy)
            ->where('status', OdkeyApproval::PENDING)->latest()->latest('id');
    }

    /** Asks the iPhone, one press at a time: a second one meanwhile waits and gets the same request. */
    private function askOnce(Model $owner, string $action, string $hash, string $summary, string $policy, int $ttl): OdkeyApproval
    {
        $ask = function () use ($owner, $action, $hash, $summary, $policy, $ttl) {
            if ($granted = $this->spend($owner, $action, $hash, $policy)) {
                return $granted;
            }

            throw new ApprovalRequired($this->waiting($owner, $action, $hash, $policy)->where('expires_at', '>', now())->first()
                ?? $this->ask($owner, $action, $hash, $summary, $policy, $ttl));
        };

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $ask();
        }

        try {
            // Longer than one call to the relay takes to give up.
            return $store->lock($this->askLockKey($owner, $action, $hash, $policy), 60)->block(20, $ask);
        } catch (LockTimeoutException $e) {
            throw new RelayError('Another request for this same action is still being sent. Try again.', previous: $e);
        }
    }

    /** @internal */
    public function askLockKey(Model $owner, string $action, string $hash, string $policy): string
    {
        return 'odkey:ask:'.hash('sha256', implode("\n", [$owner->getMorphClass(), $owner->getKey(), $action, $hash, $policy]));
    }

    /** True when this action can run now (and spends a `once` approval). Never asks the iPhone. */
    public function granted(Model $owner, string $action, mixed $payload, ?string $policy = null): bool
    {
        try {
            if ($this->isReleased($owner)) {
                return true;
            }
        } catch (AccessBlocked) {
            return false;
        }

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
        try {
            $response = $this->relay()->send('GET', '/v1/requests/'.$approval->id.'/response?wait=0');
            if ($response->status() === 200 && ! is_array($response->json())) {
                throw new RelayError('Something that is not the odkey relay answered for it.');
            }
        } catch (RelayError $e) {
            // Still pending, as below.
            report($e);

            return $approval;
        }

        if ($response->status() === 204) {
            if ($approval->expires_at->lt(now()->subSeconds(30))) {
                $this->settle($approval, ['status' => OdkeyApproval::EXPIRED, 'decided_at' => now()]);
            }

            return $approval;
        }

        if ($response->status() !== 200) {
            // Refused for good, or gone: the person asks again if it still matters.
            if (in_array($response->status(), [404, 410], true) || AccessBlocked::fromRelay($response) !== null) {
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
        $device = $approval->device()->active()->first(); // one removed meanwhile can't answer

        $valid = ($answer['request_id'] ?? null) === $approval->id
            && in_array($decision, [OdkeyApproval::APPROVED, OdkeyApproval::DENIED], true)
            && ($decision === OdkeyApproval::DENIED || ($ttl !== null && $ttl >= 1 && $ttl <= $approval->ttl_requested))
            && $device !== null
            && Signature::verify($this->answerText($approval, $decision, $decision === OdkeyApproval::APPROVED ? $ttl : null),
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

    /** A sealed request only takes the answer that names this app: the older text says nothing about whose it is. */
    private function answerText(OdkeyApproval $approval, string $decision, ?int $ttl): string
    {
        return $approval->sealed_hash === null
            ? Wire::response($approval->id, $decision, $ttl)
            : Wire::actionAnswer($approval->id, $this->serviceId(), $approval->sealed_hash, $decision, $ttl);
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
        // Only from an iPhone still linked: this also covers one removed before removal ended its approvals.
        $query = $this->approvals($owner, $action)->where('status', OdkeyApproval::APPROVED)->where('approved_until', '>', now())
            ->whereHas('device', fn ($device) => $device->active());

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

    /**
     * What is being asked, sealed for this iPhone. The relay only carries it.
     *
     * @return array<string, mixed>
     */
    private function contents(Model $owner, OdkeyDevice $device, string $id, string $action, string $hash, string $summary): array
    {
        if ($box = $this->box($owner, $device)) {
            return ['action_format' => 2, 'sealed_details' => Seal::seal(Wire::actionDetails([
                'action' => $action,
                'summary' => $summary,
                'account' => method_exists($owner, 'odkeyAccountLabel') ? $owner->odkeyAccountLabel() : null,
                'payload_hash' => $hash,
            ]), $box, $id, Seal::ACTION_INFO)];
        }

        if ($this->config['require_encryption'] ?? false) {
            throw new RelayError('This iPhone can\'t receive encrypted requests yet. Update the odkey app on it, open it once and try again.');
        }

        // An older odkey app: the relay can read this, so the account label stays out. The iPhone shows
        // the one it got from the link QR, which it finds by `subject`.
        return ['action' => $action, 'summary' => $summary, 'payload_hash' => $hash];
    }

    /** The iPhone's box key. One linked before its app could open sealed requests is looked up until it can. */
    private function box(Model $owner, OdkeyDevice $device): ?string
    {
        if ($device->box_public_key !== null) {
            return $device->box_public_key;
        }

        $response = $this->relay()->send('GET', '/v1/service-links?subject='.rawurlencode($this->subject($owner)));
        $link = $response->successful() ? collect($response->json('links'))->firstWhere('id', $device->link_id) : null;
        $box = is_array($link) ? $this->verifiedBox($link, $device->iphone_id, $device->public_key) : null;
        if ($box !== null) {
            $device->forceFill(['box_public_key' => $box])->save();
        }

        return $box;
    }

    /**
     * The box key in a link, only when that iPhone's identity key signed it: the relay can't swap it.
     *
     * @param  array<string, mixed>  $link
     */
    private function verifiedBox(array $link, string $iphoneId, string $identityPublicKey): ?string
    {
        $box = $link['box_public_key'] ?? null;
        if ($box === null) {
            return null;
        }
        if (! Signature::isValidPublicKey($box) || ! Signature::verify(Wire::box($iphoneId, $box), $link['box_signature'] ?? null, $identityPublicKey)) {
            throw new RelayError('The iPhone encryption key did not match the iPhone. Nothing was sent.');
        }

        return $box;
    }

    /** Sends the request to the person's newest linked iPhone. */
    private function ask(Model $owner, string $action, string $hash, string $summary, string $policy, int $ttl): OdkeyApproval
    {
        $summary = Str::limit($summary, 497);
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
                    'policy' => $policy,
                    'ttl_requested' => $ttl,
                ] + $this->contents($owner, $device, $id, $action, $hash, $summary),
            ];
            $envelope['signature'] = $this->key()->sign(Wire::request($envelope));

            $response = $this->relay()->send('POST', '/v1/requests', $envelope);

            if ($response->status() === 422 && $response->json('error') === 'recipient_not_linked') {
                // Removed on the iPhone: forget it here and try the next one.
                $this->revoke($device);

                continue;
            }
            if ($response->status() !== 201) {
                throw $this->relayFailure($response);
            }

            return OdkeyApproval::create([
                'id' => $id,
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'device_id' => $device->id,
                'action' => $action,
                'payload_hash' => $hash,
                'sealed_hash' => isset($envelope['body']['sealed_details']) ? hash('sha256', $envelope['body']['sealed_details']) : null,
                'summary' => $summary,
                'policy' => $policy,
                'ttl_requested' => $ttl,
                'status' => OdkeyApproval::PENDING,
                'expires_at' => Carbon::parse($response->json('expires_at') ?? $expiresAt),
            ])->setRelation('device', $device);
        }

        throw new NoDeviceLinked;
    }

    private function relayFailure(Response $response): AccessBlocked|RelayError
    {
        return AccessBlocked::fromRelay($response) ?? RelayError::from($response);
    }

    private function linkCacheKey(string $code): string
    {
        return 'odkey:link:'.hash('sha256', $code);
    }
}
