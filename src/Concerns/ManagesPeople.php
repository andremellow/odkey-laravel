<?php

namespace Odkey\Laravel\Concerns;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Odkey\Laravel\ControlCenter\ControlCenterClient;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\ControlCenterError;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\NoSeatAvailable;
use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Models\OdkeyIdentity;
use Odkey\Laravel\Models\OdkeyPerson;
use Odkey\Laravel\Support\Wire;
use Throwable;

/**
 * The part of Odkey for apps installed with a code from the ODKey Control Center: the app's own
 * administrators register and cancel people, and the Control Center counts seats and tells the relay.
 *
 * Nothing the Control Center or the relay says lifts a protection. Only `state` in this app's database lets
 * someone act without a phone, and only stopRequiring() sets that.
 */
trait ManagesPeople
{
    public const ACTION_RELEASE = 'odkey.person.release';

    public const ACTION_NEW_PHONE = 'odkey.person.new_phone';

    /** Seconds before each new try; the last one repeats. */
    private const RETRY_AFTER = [5, 15, 60, 300, 900];

    private ?OdkeyIdentity $identity = null;

    private bool $migrated = false;

    // Installing

    /** Was this app installed with a code from the ODKey Control Center? */
    public function isConnected(): bool
    {
        return $this->identity() !== null;
    }

    /**
     * Ties this app to the service the code was made for. The key is made here, or is the one the app
     * already has, and only its public half leaves. Safe to repeat: the same key gets the same answer.
     *
     * @throws ControlCenterError|OdkeyNotConfigured
     */
    public function connect(#[\SensitiveParameter] string $code, bool $replace = false): OdkeyIdentity
    {
        if (! $this->isMigrated()) {
            throw new OdkeyNotConfigured('Run php artisan migrate first.');
        }
        $code = trim($code);
        $serviceId = Str::beforeLast($code, '.');
        if (! preg_match('/\Asvc-[A-Za-z0-9][A-Za-z0-9._-]{2,59}\.[A-Za-z0-9_-]{32,64}\z/', $code)) {
            throw new OdkeyNotConfigured('That is not an install code. Copy it again from the ODKey Control Center.');
        }

        $envId = $this->config['service']['id'] ?? null;
        $envKey = $this->config['service']['key'] ?? null;
        if (filled($envId) && $envId !== $serviceId) {
            throw new OdkeyNotConfigured("This app is $envId in its environment, and the code is for $serviceId. Make a code for $envId, or remove ODKEY_SERVICE_ID and ODKEY_SERVICE_KEY to start a new identity.");
        }
        if (filled($envId) !== filled($envKey)) {
            throw new OdkeyNotConfigured('Only one of ODKEY_SERVICE_ID and ODKEY_SERVICE_KEY is in the environment. Set both, or neither.');
        }
        $previous = OdkeyIdentity::where('current', true)->first();
        if ($previous !== null && $previous->service_id !== $serviceId && ! $replace) {
            throw new OdkeyNotConfigured("This app is already {$previous->service_id}. Use --force to replace it: every linked phone would have to link again.");
        }

        // Saved before the call: if the answer gets lost, the next try has the same key.
        $identity = OdkeyIdentity::firstOrCreate(['service_id' => $serviceId], filled($envKey) ? [] : [
            'private_key' => ServiceKey::generate()[0],
            'subject_secret' => bin2hex(random_bytes(32)),
        ]);
        $key = $this->identityKey($identity);
        $relay = Wire::audience($this->config['relay_url']);

        $response = $this->controlCenterClient($serviceId, $key)->send('POST', '/v1/connect', [
            'code' => $code,
            'service' => ['id' => $serviceId, 'identity_public_key' => $key->publicKey()],
            'relay' => $relay,
            'registration_proof' => $key->sign(Wire::registration($relay, $serviceId, $key->publicKey())),
        ]);
        if (! $response->successful() || $response->json('service.id') !== $serviceId) {
            throw ControlCenterError::from($response);
        }

        DB::transaction(function () use ($identity, $previous, $response) {
            $replaced = $previous !== null && ! $previous->is($identity);
            if ($replaced) {
                $previous->update(['current' => false]);
            }
            $identity->update(['current' => true, 'name' => $this->givenName($response->json('service.name'))]);
            if ($replaced) {
                $this->identity = $identity;
                $this->startOver();
            }
        });
        $this->identity = null;
        $this->relay = null;
        $this->key = null;

        return $identity;
    }

    /**
     * The service as the Control Center has it, with its seats. Also takes the name, which the Control Center decides.
     *
     * @return array{service: array{id: string, name: string, status: string}, seats: array{limit: int|null, used: int}, relay_state: string}
     *
     * @throws ControlCenterError
     */
    public function service(): array
    {
        $response = $this->controlCenter()->send('GET', '/v1/service');
        if (! $response->successful() || ! is_array($response->json('service')) || ! is_array($response->json('seats'))) {
            throw ControlCenterError::from($response);
        }
        $this->identity()->update(['name' => $this->givenName($response->json('service.name'))]);

        return $response->json();
    }

    // People

    public function person(Model $owner): ?OdkeyPerson
    {
        return OdkeyPerson::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey())->first();
    }

    /**
     * Protected actions of this person need their phone from now on. Takes a seat.
     *
     * When the Control Center doesn't answer, the person comes back `pending` and `odkey:sync` tries again; what
     * applied to them before still does until the Control Center accepts.
     *
     * @throws NoSeatAvailable|AccessBlocked|ControlCenterError
     */
    public function registerPerson(Model $owner): OdkeyPerson
    {
        $this->mustBeConnected();

        $person = $this->person($owner);
        if ($person?->isRegistered() && ! $person->pending) {
            try {
                $this->lookUp($person);
            } catch (ControlCenterError) {
                return $person;
            }
            if ($person->control_center_state === OdkeyPerson::REGISTERED) {
                return $person;
            }
        }

        $person = $this->change($owner, function (OdkeyPerson $person) {
            // Still on its way: the same order again, not a second one.
            if (! $person->pending || $person->order_state !== OdkeyPerson::ORDER_REGISTER) {
                $this->order($person, OdkeyPerson::ORDER_REGISTER);
            }
        });

        $error = $this->deliver($person);
        if ($error === null || ($error->isTemporary() && $error->status !== 401)) {
            return $person;
        }

        throw match ($error->error) {
            'no_seat' => new NoSeatAvailable($error->answer['seats']['limit'] ?? null, $error->answer['seats']['used'] ?? null),
            'service_suspended' => new AccessBlocked(AccessBlocked::SERVICE_SUSPENDED),
            default => $error,
        };
    }

    /**
     * Blocks this person's protected actions now, ends their approvals and forgets their phones; then
     * gives the seat back. Works with the Control Center down: it is told later by `odkey:sync`.
     *
     * This doesn't lift the protection. For that, see stopRequiring().
     */
    public function cancelPerson(Model $owner): OdkeyPerson
    {
        $this->mustBeConnected();

        return $this->endPerson($owner, OdkeyPerson::CANCELLED);
    }

    /**
     * Lets this person do protected actions without a phone, and gives the seat back. `$by`, an
     * administrator, approves it on their own phone. Your app decides who is an administrator.
     *
     * @throws ApprovalRequired|ApprovalDenied|NoDeviceLinked|AccessBlocked
     */
    public function stopRequiring(Model $owner, Model $by): OdkeyPerson
    {
        $this->mustBeConnected();
        $this->approveAs($by, self::ACTION_RELEASE, ['subject' => $this->subject($owner)],
            'Let '.$this->label($owner).' do protected actions without a phone');

        return $this->endPerson($owner, OdkeyPerson::RELEASED);
    }

    /**
     * For someone who lost their phone: `$by`, an administrator, approves on their own phone, the lost
     * one is cut, and the person can scan a new QR. The seat stays.
     *
     * @throws ApprovalRequired|ApprovalDenied|NoDeviceLinked|AccessBlocked
     */
    public function replacePhone(Model $owner, Model $by): void
    {
        $this->mustBeConnected();
        $this->approveAs($by, self::ACTION_NEW_PHONE, ['subject' => $this->subject($owner)],
            'Cut the phone of '.$this->label($owner).' and let them link a new one');
        $this->cutPhones($owner);
    }

    /**
     * Cuts every phone of this person with nobody approving. Only for a command on the server, when no
     * administrator has a phone left; a screen uses replacePhone().
     *
     * @internal
     *
     * @return int how many were cut
     */
    public function cutPhones(Model $owner): int
    {
        $this->mustBeConnected();
        $cut = 0;
        // Here first: from now on nothing those phones answer counts, whatever happens to the relay.
        $this->change($owner, function (OdkeyPerson $person) use ($owner, &$cut) {
            $person->link_epoch++;
            foreach ($this->devices($owner) as $device) {
                $device->unlink_pending = true;
                $this->revoke($device);
                $cut++;
            }
        });
        $this->unlinkOnRelay(OdkeyDevice::where('owner_type', $owner->getMorphClass())->where('owner_id', $owner->getKey()));

        return $cut;
    }

    /** Asks the Control Center how this person's registration is going. Changes only what the screen shows. */
    public function refreshPerson(Model $owner): ?OdkeyPerson
    {
        $this->mustBeConnected();
        $person = $this->person($owner);
        if ($person !== null && ! $person->pending) {
            $this->lookUp($person);
        }

        return $person;
    }

    /**
     * Sends again what hasn't arrived. Runs every minute from the app's scheduler.
     *
     * @return int how many are still waiting
     */
    public function sync(): int
    {
        if (! $this->isConnected()) {
            return 0;
        }
        OdkeyPerson::where('pending', true)
            ->where(fn ($query) => $query->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
            ->eachById(fn (OdkeyPerson $person) => $this->deliver($person));
        $this->unlinkOnRelay(OdkeyDevice::query());

        return OdkeyPerson::where('pending', true)->count() + OdkeyDevice::where('unlink_pending', true)->count();
    }

    // Inside

    private function identity(): ?OdkeyIdentity
    {
        // An app from before the Control Center can update this package and not migrate.
        if (! $this->isMigrated()) {
            return null;
        }
        $this->identity ??= OdkeyIdentity::where('current', true)->first();

        $envId = $this->config['service']['id'] ?? null;
        if ($this->identity !== null && filled($envId) && $envId !== $this->identity->service_id) {
            throw new OdkeyNotConfigured("ODKEY_SERVICE_ID is $envId, but this app was installed as {$this->identity->service_id}. Remove it from the environment, or install again.");
        }

        return $this->identity;
    }

    private function isMigrated(): bool
    {
        $model = new OdkeyIdentity;

        // Asked first: on PostgreSQL a query on a missing table would break the app's open transaction.
        return $this->migrated = $this->migrated || Schema::connection($model->getConnectionName())->hasTable($model->getTable());
    }

    private function identityKey(OdkeyIdentity $identity): ServiceKey
    {
        return ServiceKey::fromEnv(filled($this->config['service']['key'] ?? null)
            ? $this->config['service']['key'] : $this->identitySecret($identity, 'private_key'));
    }

    private function identitySecret(OdkeyIdentity $identity, string $field): ?string
    {
        try {
            return $identity->{$field};
        } catch (DecryptException) {
            throw new OdkeyNotConfigured('This app\'s odkey identity can\'t be read, because APP_KEY changed. Put the old one in APP_PREVIOUS_KEYS.');
        }
    }

    private function controlCenter(): ControlCenterClient
    {
        $this->mustBeConnected();

        return $this->controlCenterClient($this->serviceId(), $this->key());
    }

    private function controlCenterClient(string $serviceId, ServiceKey $key): ControlCenterClient
    {
        $url = $this->config['control_center_url'] ?? null;
        if (blank($url)) {
            throw new OdkeyNotConfigured('ODKEY_CONTROL_CENTER_URL is empty. Remove it to use the ODKey Control Center.');
        }

        return new ControlCenterClient($this->http, $url, $serviceId, $key);
    }

    private function mustBeConnected(): void
    {
        if (! $this->isConnected()) {
            throw new OdkeyNotConfigured('Install this app with a code from the ODKey Control Center first: php artisan odkey:install <code>.');
        }
    }

    private function givenName(mixed $name): ?string
    {
        return is_string($name) && $name !== '' ? mb_substr($name, 0, 120) : null;
    }

    private function label(Model $owner): string
    {
        $label = method_exists($owner, 'odkeyAccountLabel') ? $owner->odkeyAccountLabel() : null;

        return $label ?? class_basename($owner).' '.$owner->getKey();
    }

    /** True when this person acts without a phone. Throws when they can't act at all. */
    private function isReleased(Model $owner): bool
    {
        $person = $this->isConnected() ? $this->person($owner) : null;
        if ($person?->isCancelled()) {
            throw new AccessBlocked(AccessBlocked::CANCELLED);
        }

        return $person?->isReleased() ?? false;
    }

    /** An approval for managing people. Being released doesn't count: it always takes a phone. */
    private function approveAs(Model $by, string $action, array $payload, string $summary): void
    {
        $this->isReleased($by); // throws for someone cancelled
        $this->approve($by, $action, $payload, $summary, OdkeyApproval::ONCE, 300);
    }

    /**
     * Can this person be shown a QR? Before the relay knows about them, it would refuse the link.
     *
     * @throws AccessBlocked
     */
    public function ensureCanLink(Model $owner): void
    {
        if (! $this->isConnected()) {
            return;
        }
        $person = $this->person($owner);
        if ($person?->isCancelled()) {
            throw new AccessBlocked(AccessBlocked::CANCELLED);
        }
        if (! $person?->isRegistered()) {
            throw new AccessBlocked($person?->pending && $person->order_state === OdkeyPerson::ORDER_REGISTER
                ? AccessBlocked::PENDING : AccessBlocked::NOT_REGISTERED);
        }

        if (! $person->pending && ($person->relay_state !== 'applied' || $person->link_by?->isPast())) {
            try {
                $this->lookUp($person);
            } catch (ControlCenterError $e) {
                report($e);
            }
        }
        if ($person->control_center_state !== OdkeyPerson::REGISTERED) {
            throw new AccessBlocked(AccessBlocked::NOT_REGISTERED);
        }
        if ($person->relay_state !== 'applied') {
            throw new AccessBlocked(AccessBlocked::PENDING);
        }
    }

    private function endPerson(Model $owner, string $state): OdkeyPerson
    {
        $person = $this->change($owner, function (OdkeyPerson $person) use ($owner, $state) {
            $person->state = $state;
            $person->link_epoch++;
            foreach ($this->devices($owner) as $device) {
                $this->revoke($device);
            }
            $this->order($person, OdkeyPerson::ORDER_REMOVE);
        });

        // Already blocked here. The Control Center tells the relay; if it can't be reached, odkey:sync goes on.
        $this->deliver($person);

        return $person;
    }

    /** Changes the person's row alone: linking a phone takes the same lock. */
    private function change(Model $owner, Closure $change): OdkeyPerson
    {
        $id = OdkeyPerson::firstOrCreate(
            ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()],
            ['subject' => $this->subject($owner)],
        )->id;

        return DB::connection((new OdkeyPerson)->getConnectionName())->transaction(function () use ($id, $change) {
            $person = OdkeyPerson::whereKey($id)->lockForUpdate()->firstOrFail();
            $change($person);
            $person->save();

            return $person;
        });
    }

    private function order(OdkeyPerson $person, string $state): void
    {
        $person->fill([
            'order_state' => $state, 'revision' => $person->revision + 1, 'pending' => true,
            'ordered_at' => now(), 'attempts' => 0, 'retry_at' => null, 'last_error' => null,
        ]);
    }

    /** Sends the person's last order. Null when the Control Center took it (or a newer one replaced it meanwhile). */
    private function deliver(OdkeyPerson $person): ?ControlCenterError
    {
        for ($try = 0; $try < 3; $try++) {
            $sent = $person->revision;
            try {
                $response = $this->controlCenter()->send('PUT', '/v1/people/'.$person->subject, ['revision' => $sent, 'state' => $person->order_state]);
                // This number was already used for the other state: also a database from a backup.
                if ($response->status() === 409 && $response->json('error') === 'revision_conflict') {
                    $last = $response->json('revision');
                    $this->record($person, $sent, ['revision' => max($sent, is_int($last) ? $last : 0) + 1]);
                    if (! $person->pending) {
                        return null;
                    }

                    continue;
                }
                $answer = $this->answered($person, $response->successful() ? $response->json('person') : null) ?? throw ControlCenterError::from($response);
            } catch (Throwable $e) {
                $error = $e instanceof ControlCenterError ? $e : new ControlCenterError($e->getMessage(), 'not_sent', previous: $e);
                $this->failed($person, $sent, $error);

                return $error;
            }

            // The Control Center has a later order than any this app remembers giving: this database came from a
            // backup. The order is still what the app wants, so it goes again with a number above that.
            $behind = $response->json('result') === 'stale' && $answer['revision'] > $sent;
            $this->record($person, $sent, $behind ? ['revision' => $answer['revision'] + 1] : [
                'pending' => false, 'attempts' => 0, 'retry_at' => null, 'last_error' => null,
                'control_center_state' => $answer['state'], 'relay_state' => $answer['relay_state'], 'link_by' => $answer['link_by'],
            ] + ($person->order_state === OdkeyPerson::ORDER_REGISTER && $answer['state'] === OdkeyPerson::REGISTERED
                ? ['state' => OdkeyPerson::REGISTERED] : []));

            if (! $behind || ! $person->pending) {
                return null;
            }
        }

        return null; // Still pending: odkey:sync goes on.
    }

    private function failed(OdkeyPerson $person, int $sent, ControlCenterError $error): void
    {
        // A removal never gives up: someone blocked here must not keep the seat, nor stay allowed on the relay.
        $temporary = $error->isTemporary() || $person->order_state === OdkeyPerson::ORDER_REMOVE;
        $wait = max(self::RETRY_AFTER[min($person->attempts, count(self::RETRY_AFTER) - 1)], $error->retryAfter ?? 0);
        $this->record($person, $sent, ['last_error' => $error->error] + ($temporary
            ? ['attempts' => $person->attempts + 1, 'retry_at' => now()->addSeconds($wait)]
            : ['pending' => false]));

        // No seat is an answer for the administrator, not a fault. A short outage passes by itself.
        if ($error->status === 401 || (! $error->isTemporary() && $error->error !== 'no_seat')
            || ($temporary && $person->ordered_at?->lt(now()->subMinutes(5)))) {
            report($error);
        }
    }

    /**
     * Writes the outcome of the order `$sent`, unless a newer order took its place.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function record(OdkeyPerson $person, int $sent, array $attributes): void
    {
        OdkeyPerson::whereKey($person->id)->where('revision', $sent)->update($attributes + ['updated_at' => now()]);
        $person->refresh();
    }

    /** @throws ControlCenterError */
    private function lookUp(OdkeyPerson $person): void
    {
        $response = $this->controlCenter()->send('GET', '/v1/people/'.$person->subject);
        $unknown = $response->status() === 404 && $response->json('error') === 'person_not_found';
        $answer = $unknown ? ['state' => null, 'relay_state' => null, 'link_by' => null]
            : $this->answered($person, $response->successful() ? $response->json('person') : null);

        $this->record($person, $person->revision, [
            'control_center_state' => ($answer ?? throw ControlCenterError::from($response))['state'],
            'relay_state' => $answer['relay_state'],
            'link_by' => $answer['link_by'],
        ]);
    }

    /**
     * The person in the Control Center's answer, or null when it isn't one.
     *
     * @return array{state: string, revision: int, relay_state: string|null, link_by: Carbon|null}|null
     */
    private function answered(OdkeyPerson $person, mixed $answer): ?array
    {
        if (! is_array($answer) || ($answer['subject'] ?? null) !== $person->subject
            || ! is_string($answer['state'] ?? null) || ! is_int($answer['revision'] ?? null)) {
            return null;
        }
        $linkBy = $answer['link_by'] ?? null;

        return [
            'state' => substr($answer['state'], 0, 16),
            'revision' => $answer['revision'],
            'relay_state' => is_string($answer['relay_state'] ?? null) ? substr($answer['relay_state'], 0, 16) : null,
            // In the timezone of the app, as the database keeps it.
            'link_by' => is_string($linkBy) && strtotime($linkBy) !== false ? Carbon::parse($linkBy)->setTimezone(now()->getTimezone()) : null,
        ];
    }

    /** Tells the relay about phones already cut here. What fails waits for the next sync. */
    private function unlinkOnRelay($devices): void
    {
        foreach ($devices->where('unlink_pending', true)->get() as $device) {
            // Linked again while the others were being told: the relay would end the new link.
            if (! $device->fresh()?->unlink_pending) {
                continue;
            }
            try {
                $response = $this->relay()->send('DELETE', '/v1/service-links/'.rawurlencode($device->link_id));
                if ($response->successful() || $response->status() === 404) {
                    $device->forceFill(['unlink_pending' => false])->save();
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Another service took this app's place: its phones and seats don't come along. */
    private function startOver(): void
    {
        OdkeyDevice::active()->get()->each(fn (OdkeyDevice $device) => $this->revoke($device));
        OdkeyDevice::where('unlink_pending', true)->update(['unlink_pending' => false]);
        OdkeyPerson::query()->eachById(function (OdkeyPerson $person) {
            // The new identity has its own subject secret, and its QRs carry what that one makes.
            $person->subject = $this->subjectOf($person->owner_type, $person->owner_id);
            $person->fill(['link_epoch' => $person->link_epoch + 1, 'pending' => false, 'control_center_state' => null, 'relay_state' => null, 'link_by' => null]);
            if ($person->isRegistered()) {
                $this->order($person, OdkeyPerson::ORDER_REGISTER);
            }
            $person->save();
        });
    }
}
