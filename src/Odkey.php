<?php

namespace Odkey\Laravel;

use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
use Odkey\Laravel\Models\OdkeyApprovalRequest;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Models\OdkeyPerson;
use Odkey\Laravel\Relay\RelayClient;
use Odkey\Laravel\Support\Wire;
use RuntimeException;
use Throwable;

/**
 * What the app calls: link a person's phones, and ask them to approve actions.
 *
 *     Odkey::authorize($user, 'feedback.template.publish', $data, 'Publish "Welcome"');
 *
 * returns when the phone approved (a `once` approval is spent right there), and otherwise throws
 * ApprovalRequired (wait, then call it again), ApprovalDenied, NoDeviceLinked or AccessBlocked.
 */
class Odkey
{
    use ManagesPeople;

    public const ACTION_LINK = 'odkey.device.link';

    public const ACTION_UNLINK = 'odkey.device.unlink';

    /** Seconds for a call that the rest can go on without: under 5 with what comes around it. */
    private const SHORT_CALL = 4.5;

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
     * A QR for this person to link a phone. With phones already linked, one of them approves first.
     *
     * @throws ApprovalRequired|ApprovalDenied|AccessBlocked
     */
    public function startLink(Model $owner): LinkSession
    {
        $this->ensureCanLink($owner);
        // Before asking: a phone cut after it approved leaves this code good for nothing.
        $epoch = $this->isConnected() ? $this->person($owner)?->link_epoch : null;
        if (($this->config['require_approval_to_add_device'] ?? true) && $this->hasDevice($owner)) {
            try {
                $this->approve($owner, self::ACTION_LINK, ['subject' => $this->subject($owner)],
                    'Link another phone to this account', OdkeyApproval::WINDOW, 600);
            } catch (NoDeviceLinked $e) {
                // The account was removed on every phone it had, and this app just found out: this is a first one again.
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
            'epoch' => $epoch,
        ]), $expiresAt->copy()->addMinute());

        return new LinkSession($code, 'odkey://service?d='.Wire::base64Url(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $expiresAt);
    }

    /**
     * Checks whether the phone scanned the QR. Null while it hasn't (or the code is no longer this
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

            throw new RelayError("The phone's key did not match the link code. Nothing was linked.");
        }

        $this->cache->forget($this->linkCacheKey($code));

        $attributes = [
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => $owner->getKey(),
            'iphone_id' => $link['iphone_id'],
            'name' => $link['iphone_name'] ?? null,
            'public_key' => $link['identity_public_key'],
            'short_code' => Wire::shortCode($this->key()->publicKey(), $link['identity_public_key']),
            'linked_at' => now(),
            'revoked_at' => null,
        ];
        if (! $this->isConnected()) {
            return $this->storeDevice($link, $attributes);
        }

        return $this->linkRegistered($owner, $link, $attributes, $pending['epoch'] ?? null);
    }

    /**
     * Stores the phone with its keys, or writes over what was stored of this same link.
     *
     * @param  array<string, mixed>  $link
     * @param  array<string, mixed>  $attributes
     */
    private function storeDevice(array $link, array $attributes): OdkeyDevice
    {
        return DB::connection((new OdkeyDevice)->getConnectionName())->transaction(function () use ($link, $attributes) {
            // The other keys are proven by this one: with a new one, those stored prove nothing.
            $known = OdkeyDevice::where('link_id', $link['id'])->first();
            if ($known !== null && $known->public_key !== $attributes['public_key']) {
                $attributes += ['box_public_key' => null, 'call_public_key' => null, 'call_key_issued_at' => null];
            }
            $device = OdkeyDevice::updateOrCreate(['link_id' => $link['id']], $attributes);
            $this->takeKeys($device, $link);

            return $device;
        });
    }

    /**
     * Stores the phone only if the person wasn't cancelled, nor their phones cut, since the QR was shown.
     *
     * @param  array<string, mixed>  $link
     * @param  array<string, mixed>  $attributes
     */
    private function linkRegistered(Model $owner, array $link, array $attributes, ?int $epoch): ?OdkeyDevice
    {
        $device = DB::connection((new OdkeyPerson)->getConnectionName())->transaction(function () use ($owner, $link, $attributes, $epoch) {
            $person = OdkeyPerson::whereKey($this->person($owner)?->id)->lockForUpdate()->first();
            if ($person === null || ! $person->isRegistered() || $person->link_epoch !== $epoch) {
                return null;
            }
            $person->update(['link_by' => null]);

            // Cut before and linked again: what the relay still had to be told no longer applies.
            return $this->storeDevice($link, $attributes + ['unlink_pending' => false]);
        });
        if ($device === null) {
            $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($link['id']));

            throw new AccessBlocked(AccessBlocked::NOT_REGISTERED);
        }

        return $device;
    }

    /**
     * Removes a phone. One of the person's linked phones approves it, which may be the same one (a stolen
     * password can't take it off the account); removing it on the phone itself needs nothing here.
     *
     * @throws ApprovalRequired|ApprovalDenied
     */
    public function unlink(Model $owner, OdkeyDevice $device): void
    {
        if ($device->owner_type !== $owner->getMorphClass() || (string) $device->owner_id !== (string) $owner->getKey()) {
            throw new NoDeviceLinked;
        }

        $this->approve($owner, self::ACTION_UNLINK, ['link_id' => $device->link_id],
            'Remove '.($device->name ?: 'this phone').' from this account', OdkeyApproval::ONCE, 300);

        $response = $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($device->link_id));
        if (! $response->successful() && $response->status() !== 404) {
            throw RelayError::from($response);
        }
        $this->revoke($device);
    }

    /**
     * Forgets a phone and ends what it approved. What waits goes on only while another phone can still answer,
     * or did, and without the answer of this one: it must not count if the same phone is linked again.
     */
    private function revoke(OdkeyDevice $device): void
    {
        DB::connection($device->getConnectionName())->transaction(function () use ($device) {
            $device->forceFill(['revoked_at' => now()])->save();
            OdkeyApprovalRequest::where('device_id', $device->id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]);
            OdkeyApprovalRequest::where('device_id', $device->id)->whereNotNull('decision')
                ->whereHas('approval', fn ($approval) => $approval->where('status', OdkeyApproval::PENDING))
                ->update(['decision' => null, 'ttl_granted' => null, 'updated_at' => now()]);

            $ended = ['status' => OdkeyApproval::EXPIRED, 'updated_at' => now()];
            OdkeyApproval::where('device_id', $device->id)->where('status', OdkeyApproval::APPROVED)->update($ended);
            OdkeyApproval::where('status', OdkeyApproval::PENDING)
                ->where(fn ($query) => $query->where('device_id', $device->id)
                    ->orWhereHas('requests', fn ($request) => $request->where('device_id', $device->id)))
                ->whereDoesntHave('requests', fn ($request) => $request
                    ->whereHas('device', fn ($other) => $other->active())
                    ->where(fn ($query) => $query->whereNull('ended_at')->orWhereNotNull('decision')))
                ->update($ended);
        });
    }

    // Approvals

    /**
     * Returns the approval once the phone approved this action (with this data, for `once`).
     *
     * For someone an administrator released with stopRequiring() it returns at once, with one that was
     * never stored (`not_required`).
     *
     * @throws ApprovalRequired the request is waiting on the person's phones: show it and call again
     * @throws ApprovalDenied denied on the phone, or expired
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

        // More than one only when presses crossed; the phone shows them all, and any of them counts.
        $waiting = $denied = null;
        foreach ($this->waiting($owner, $action, $hash, $policy)->get() as $pending) {
            $this->refresh($pending);
            if ($pending->isUsable()) {
                return $this->spend($owner, $action, $hash, $policy) ?? throw new ApprovalDenied($pending);
            }
            if ($pending->isPending()) {
                $waiting ??= $pending;
            } elseif ($pending->status === OdkeyApproval::DENIED) {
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

    /** Asks the phones, one press at a time: a second one meanwhile waits and gets the same request. */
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
            // Longer than asking takes: 5 seconds for the keys and 15 for the requests.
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

    /** True when this action can run now (and spends a `once` approval). Never asks the phone. */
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
     * Fetches the phones' answers, if any, and records the outcome. Safe to call as often as the UI polls.
     *
     * The relay hands an answer out once, so refreshes of one approval run one at a time: a second
     * tab polling meanwhile gets the approval as it is, and never marks it expired after a 404.
     *
     * The check that settles it then takes the request off the other phones.
     */
    public function refresh(OdkeyApproval $approval): OdkeyApproval
    {
        if ($approval->status !== OdkeyApproval::PENDING) {
            return $approval;
        }

        $store = $this->cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock('odkey:refresh:'.$approval->id, 30) : null;
        if ($lock !== null && ! $lock->get()) {
            return $approval;
        }

        $unanswered = [];
        try {
            $approval->refresh();
            if ($approval->status === OdkeyApproval::PENDING) {
                $unanswered = $this->fetchAnswers($approval);
            }
        } finally {
            $lock?->release();
        }
        $this->withdraw($unanswered);

        return $approval;
    }

    /**
     * Reads what the relay has for each phone asked, and settles the approval if that gives an outcome: a denial
     * before any approval, and of two approvals the one that grants less time.
     *
     * @return list<string> the requests to take back: those still open, if this check settled the approval
     */
    private function fetchAnswers(OdkeyApproval $approval): array
    {
        $requests = $approval->requests()->with('device')->get();
        if ($requests->isEmpty()) {
            // Asked of one phone, or from before several were asked.
            $requests->push($approval->requests()->make([
                'id' => $approval->id, 'device_id' => $approval->device_id, 'sealed_hash' => $approval->sealed_hash, 'expires_at' => $approval->expires_at,
            ]));
        }

        $open = $requests->filter->isOpen();
        // A phone removed meanwhile can't answer.
        [$asked, $removed] = $open->partition(fn (OdkeyApprovalRequest $request) => $request->device?->isActive() ?? false);
        $removed->each(fn (OdkeyApprovalRequest $request) => $this->end($request));

        $answers = $this->relay()->sendMany($asked->mapWithKeys(
            fn (OdkeyApprovalRequest $request) => [$request->id => ['GET', '/v1/requests/'.$request->id.'/response?wait=0']])->all());
        // Again, as they are now: reading may have taken a while.
        $requests->load('device');
        // Denials first: if storing stops halfway, what is left is the denial and not only an approval.
        $asked->map(fn (OdkeyApprovalRequest $request) => [$request, $this->judge($approval, $request, $answers[$request->id])])
            ->filter(fn (array $judged) => $judged[1] !== null)
            ->sortBy(fn (array $judged) => ($judged[1]['decision'] ?? null) === OdkeyApproval::DENIED ? 0 : 1)
            ->each(fn (array $judged) => $this->end(...$judged));

        $counted = $requests->filter(fn (OdkeyApprovalRequest $request) => $request->decision !== null && $request->device?->isActive());
        $outcome = $counted->firstWhere('decision', OdkeyApproval::DENIED) ?? $counted->sortBy('ttl_granted')->first();
        $open = $requests->filter->isOpen();
        if ($outcome === null && $open->isNotEmpty()) {
            return [];
        }

        $settled = $this->settle($approval, $outcome === null
            ? ['status' => OdkeyApproval::EXPIRED, 'decided_at' => now()]
            : [
                'status' => $outcome->decision,
                'device_id' => $outcome->device_id,
                // From when the answer came: one used only later gives no more time.
                'decided_at' => $outcome->ended_at,
                'approved_until' => $outcome->decision === OdkeyApproval::APPROVED ? $outcome->ended_at->addSeconds($outcome->ttl_granted) : null,
            ], $outcome);

        return $settled ? $open->pluck('id')->values()->all() : [];
    }

    /**
     * What the relay's answer for one phone's request ends it with: its decision, or nothing when it can no
     * longer be answered. Null while it stays open, because that says nothing for sure.
     *
     * @return array{decision?: string, ttl_granted?: int|null}|null
     */
    private function judge(OdkeyApproval $approval, OdkeyApprovalRequest $request, Response|RelayError $response): ?array
    {
        if ($response instanceof Response && $response->status() === 200 && ! is_array($response->json())) {
            $response = new RelayError('Something that is not the odkey relay answered for it.');
        }
        if ($response instanceof RelayError) {
            report($response);

            return null;
        }

        if ($response->status() === 204) {
            return $request->expires_at->lt(now()->subSeconds(30)) ? [] : null;
        }

        if ($response->status() !== 200) {
            // Refused for good, or gone: the person asks again if it still matters.
            if (in_array($response->status(), [404, 410], true) || AccessBlocked::fromRelay($response) !== null) {
                return [];
            }
            // The next refresh asks again. Reported, so an outage is seen.
            report(RelayError::from($response));

            return null;
        }

        $answer = $response->json();
        if (! $this->isAnswerOf($approval, $request, $answer)) {
            // Not signed by this person's phone for this request: treat as no answer at all.
            report(new RelayError('odkey: an answer for approval '.$approval->id.' did not verify and was ignored.'));

            return [];
        }

        return ['decision' => $answer['decision'], 'ttl_granted' => $answer['decision'] === OdkeyApproval::APPROVED ? (int) $answer['ttl_granted'] : null];
    }

    /**
     * Did this phone, still linked, sign this answer for this request of this app? Its deciding key signs both
     * decisions. Its checking key asks for no biometrics, so it only denies.
     *
     * @param  array<string, mixed>  $answer
     */
    private function isAnswerOf(OdkeyApproval $approval, OdkeyApprovalRequest $request, array $answer): bool
    {
        $decision = $answer['decision'] ?? null;
        $signature = $answer['response_signature'] ?? null;
        $ttl = is_numeric($answer['ttl_granted'] ?? null) ? (int) $answer['ttl_granted'] : null;
        $device = $request->device;

        // One asked in the clear, by an older version of this package, has no hash: its answer names no app.
        if (($answer['request_id'] ?? null) !== $request->id || ! is_string($signature) || $request->sealed_hash === null || ! $device?->isActive()
            || ! in_array($decision, [OdkeyApproval::APPROVED, OdkeyApproval::DENIED], true)
            || ($decision === OdkeyApproval::APPROVED && ($ttl === null || $ttl < 1 || $ttl > $approval->ttl_requested))) {
            return false;
        }

        $text = Wire::actionAnswer($request->id, $this->serviceId(), $request->sealed_hash, $decision, $decision === OdkeyApproval::APPROVED ? $ttl : null);

        return Signature::verify($text, $signature, $device->public_key)
            || ($decision === OdkeyApproval::DENIED && Signature::verify($text, $signature, $device->call_public_key));
    }

    /**
     * Nobody can answer this request any more. Stored at once, because the relay gives an answer only once; the
     * only request of an approval has no row, and its outcome goes straight to the approval.
     *
     * Stored only while the request is open: a removal of the phone at the same instant either ended it before,
     * or comes after and takes the answer away.
     *
     * @param  array{decision?: string, ttl_granted?: int|null}  $answer
     */
    private function end(OdkeyApprovalRequest $request, array $answer = []): void
    {
        $request->fill($answer + ['ended_at' => now()]);
        if (! $request->exists) {
            return;
        }

        $stored = OdkeyApprovalRequest::whereKey($request->id)->whereNull('ended_at')->update($request->getDirty() + ['updated_at' => now()]);
        if ($stored === 1) {
            $request->syncOriginal();

            return;
        }

        try {
            $request->refresh();
        } catch (ModelNotFoundException) {
            // The phone's row was deleted, and this one with it: that phone didn't answer.
            $request->fill(['decision' => null, 'ttl_granted' => null]);
        }
    }

    /**
     * Takes requests back from the phones that didn't answer. Nothing depends on it: a relay that can't do it,
     * or doesn't answer, leaves them on those phones until their time ends.
     *
     * @param  list<string>  $requestIds
     */
    private function withdraw(array $requestIds): void
    {
        if ($requestIds !== []) {
            $this->relay()->sendMany(array_map(fn (string $id) => ['DELETE', '/v1/requests/'.$id], $requestIds), self::SHORT_CALL);
        }
    }

    /**
     * Records an outcome only on an approval that is still pending, then reloads it. True if this call did.
     *
     * An answer counts only while its phone is linked and the answer is still stored. The phone's row is locked:
     * a removal comes before, or after and ends what was settled here. Tried again when the database is locked,
     * because the relay gives an answer only once.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function settle(OdkeyApproval $approval, array $attributes, ?OdkeyApprovalRequest $outcome): bool
    {
        $settled = DB::connection($approval->getConnectionName())->transaction(function () use ($approval, $attributes, $outcome) {
            if ($outcome !== null) {
                $device = OdkeyDevice::whereKey($outcome->device_id)->lockForUpdate()->first();
                if (! $device?->isActive() || ($outcome->exists && $outcome->fresh()?->decision === null)) {
                    return 0;
                }
            }

            return OdkeyApproval::whereKey($approval->id)->where('status', OdkeyApproval::PENDING)->update($attributes + ['updated_at' => now()]);
        }, attempts: 3);
        $approval->refresh();

        return $settled === 1;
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
        // Only from a phone still linked: this also covers one removed before removal ended its approvals.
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
     * What is being asked, sealed for this phone. The relay only carries it.
     *
     * @return array<string, mixed>
     */
    private function contents(Model $owner, OdkeyDevice $device, string $id, string $action, string $hash, string $summary): array
    {
        return ['action_format' => 2, 'sealed_details' => Seal::seal(Wire::actionDetails([
            'action' => $action,
            'summary' => $summary,
            'account' => method_exists($owner, 'odkeyAccountLabel') ? $owner->odkeyAccountLabel() : null,
            'payload_hash' => $hash,
        ]), $device->box_public_key, $id, Seal::ACTION_INFO)];
    }

    /**
     * Takes the phones' current keys from the relay, and forgets those it no longer links. Without a usable
     * answer nothing changes.
     *
     * @param  Collection<int, OdkeyDevice>  $devices
     * @return array{lookup: RelayError|AccessBlocked|null, key: RelayError|null} what went wrong, already reported
     */
    private function updatePhones(Model $owner, Collection $devices): array
    {
        $problems = ['lookup' => null, 'key' => null];
        try {
            $links = $this->linksOf($owner);
        } catch (RelayError|AccessBlocked $e) {
            report($e);

            return ['lookup' => $e] + $problems;
        }

        foreach ($devices as $device) {
            $link = $links[$device->link_id] ?? null;
            if ($link === null) {
                $this->revoke($device);
            } else {
                // Not `??=`: after the first problem it would skip the phones that are left.
                $problem = $this->takeKeys($device, $link);
                $problems['key'] ??= $problem;
            }
        }

        return $problems;
    }

    /**
     * The phones the relay links to this person, by the id of the link.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws RelayError|AccessBlocked when there is no usable answer
     */
    private function linksOf(Model $owner): array
    {
        $response = $this->relay()->send('GET', '/v1/service-links?subject='.rawurlencode($this->subject($owner)), timeout: self::SHORT_CALL);
        if ($response->status() !== 200) {
            throw $this->relayFailure($response);
        }

        // A phone that isn't in the list is forgotten, so this has to be the relay's list and nothing else.
        $isList = is_array($response->object()->links ?? null);
        $links = $isList ? $response->json('links') : [];
        foreach ($links as $link) {
            $isList = $isList && is_array($link) && is_string($link['id'] ?? null);
        }

        return $isList ? array_column($links, null, 'id') : throw new RelayError('Something that is not the odkey relay answered for it.');
    }

    /**
     * Keeps the keys the relay gives for a phone, each only when that phone's identity key signed it: the relay
     * can't swap them. One that is missing or not signed leaves the stored one.
     *
     * @param  array<string, mixed>  $link
     * @return RelayError|null a key for sealing that the phone didn't sign, already reported
     */
    private function takeKeys(OdkeyDevice $device, array $link): ?RelayError
    {
        $problem = null;
        $box = $link['box_public_key'] ?? null;
        if ($box !== null) {
            if ($this->isSigned($box, $link['box_signature'] ?? null, fn () => Wire::box($device->iphone_id, $box), $device)) {
                $device->update(['box_public_key' => $box]);
            } else {
                report($problem = new RelayError("The phone's encryption key did not match the phone. Nothing was sent."));
            }
        }

        $callKey = $link['call_public_key'] ?? null;
        $issuedAt = $link['call_key_issued_at'] ?? null;
        if (is_int($issuedAt) && $issuedAt > 0
            && $this->isSigned($callKey, $link['call_key_signature'] ?? null, fn () => Wire::callKey($device->iphone_id, $callKey, $issuedAt), $device)) {
            // In one statement: an older key that arrives last never takes the place of a newer one.
            $newer = OdkeyDevice::whereKey($device->id)
                ->where(fn ($query) => $query->whereNull('call_key_issued_at')->orWhere('call_key_issued_at', '<', $issuedAt))
                ->update(['call_public_key' => $callKey, 'call_key_issued_at' => $issuedAt, 'updated_at' => now()]);
            if ($newer === 1) {
                $device->refresh();
            }
        }

        return $problem;
    }

    /** Is this a P-256 key that the phone's identity key signed, in this text? */
    private function isSigned(mixed $key, mixed $signature, Closure $text, OdkeyDevice $device): bool
    {
        return is_string($key) && is_string($signature) && Signature::isValidPublicKey($key) && Signature::verify($text(), $signature, $device->public_key);
    }

    /**
     * Sends the request to every linked phone of the person, sealed for each one alone.
     *
     * @throws NoDeviceLinked|AccessBlocked|RelayError when no phone was asked; then nothing is left waiting
     */
    private function ask(Model $owner, string $action, string $hash, string $summary, string $policy, int $ttl): OdkeyApproval
    {
        $devices = $this->devices($owner);
        if ($devices->isEmpty()) {
            throw new NoDeviceLinked;
        }
        $summary = Str::limit($summary, 497);
        $problems = $this->updatePhones($owner, $devices);

        $expiresAt = now()->addSeconds(min(60, (int) $this->config['request_ttl']))->startOfSecond();
        $envelopes = [];
        foreach ($devices as $device) {
            if ($device->isActive() && $device->box_public_key !== null) {
                $envelopes[$device->id] = $this->envelope($owner, $device, $action, $hash, $summary, $policy, $ttl, $expiresAt);
            }
        }
        $answers = $this->relay()->sendMany(array_map(fn (array $envelope) => ['POST', '/v1/requests', $envelope], $envelopes));

        $asked = $inDoubt = $failures = [];
        foreach ($devices->whereIn('id', array_keys($envelopes)) as $device) {
            $answer = $answers[$device->id];
            $waitsUntil = null;
            if ($answer instanceof Response && $answer->status() === 201) {
                $waitsUntil = $this->waitsUntil($answer, $expiresAt);
                $answer = $waitsUntil === null ? new RelayError('Something that is not the odkey relay answered for it.') : $answer;
            }
            $status = $answer instanceof Response ? $answer->status() : null;
            if ($status === 422 && $answer->json('error') === 'recipient_not_linked') {
                // Removed on the phone: forget it here too.
                $this->revoke($device);

                continue;
            }

            $request = [
                'id' => $envelopes[$device->id]['id'],
                'device_id' => $device->id,
                'sealed_hash' => hash('sha256', $envelopes[$device->id]['body']['sealed_details']),
                'expires_at' => $expiresAt,
            ];
            if ($waitsUntil !== null) {
                $asked[] = ['expires_at' => $waitsUntil] + $request;

                continue;
            }
            $failures[] = $failure = $answer instanceof Response ? $this->relayFailure($answer) : $answer;
            report($failure);
            // Anything but a refusal may have reached the phone.
            if ($status === null || $status < 400 || $status >= 500) {
                $inDoubt[] = $request;
            }
        }
        if ($asked === []) {
            throw $this->whyNobodyWasAsked($devices, $failures, $problems);
        }

        $requests = [...$asked, ...$inDoubt];

        return DB::connection((new OdkeyApproval)->getConnectionName())->transaction(function () use ($owner, $action, $hash, $summary, $policy, $ttl, $requests) {
            $approval = OdkeyApproval::create([
                'owner_type' => $owner->getMorphClass(),
                'owner_id' => $owner->getKey(),
                'action' => $action,
                'payload_hash' => $hash,
                'summary' => $summary,
                'policy' => $policy,
                'ttl_requested' => $ttl,
                'status' => OdkeyApproval::PENDING,
                'expires_at' => max(array_column($requests, 'expires_at')),
            ] + $requests[0]);
            if (count($requests) > 1) {
                $approval->requests()->createMany($requests);
            }

            return $approval;
        });
    }

    /**
     * Until when the relay lets the phone answer: never past what was asked, and in the timezone of the app, as
     * the database keeps it. Null when that isn't a time.
     */
    private function waitsUntil(Response $response, CarbonInterface $asked): ?CarbonInterface
    {
        $expires = $response->json('expires_at');
        if ($expires === null) {
            return $asked;
        }
        // Words such as "tomorrow" would be read as a time too.
        if (! is_string($expires) || preg_match('/^\d{4}-\d\d-\d\dT/', $expires) !== 1) {
            return null;
        }

        try {
            return Carbon::parse($expires)->setTimezone($asked->getTimezone())->min($asked);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** @return array<string, mixed> the signed request for one phone */
    private function envelope(Model $owner, OdkeyDevice $device, string $action, string $hash, string $summary, string $policy, int $ttl, CarbonInterface $expiresAt): array
    {
        $id = (string) Str::ulid();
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

        return $envelope + ['signature' => $this->key()->sign(Wire::request($envelope))];
    }

    /**
     * `NoDeviceLinked` only when the relay said so of every phone: startLink() then shows a QR with nobody
     * approving it.
     *
     * @param  Collection<int, OdkeyDevice>  $devices
     * @param  list<RelayError|AccessBlocked>  $failures  of the requests sent
     * @param  array{lookup: RelayError|AccessBlocked|null, key: RelayError|null}  $problems
     */
    private function whyNobodyWasAsked(Collection $devices, array $failures, array $problems): RuntimeException
    {
        $blocked = collect([...$failures, $problems['lookup']])->first(fn (?Throwable $failure) => $failure instanceof AccessBlocked);

        return $blocked
            ?? ($devices->contains(fn (OdkeyDevice $device) => $device->isActive()) ? null : new NoDeviceLinked)
            ?? $failures[0] ?? $problems['lookup'] ?? $problems['key']
            ?? new RelayError('This phone can\'t receive encrypted requests yet. Update the odkey app on it, open it once and try again.');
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
