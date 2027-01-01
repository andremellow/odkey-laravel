<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\ControlCenterError;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\NoSeatAvailable;
use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Models\OdkeyIdentity;
use Odkey\Laravel\Models\OdkeyPerson;
use Odkey\Laravel\Support\Wire;
use Odkey\Laravel\Tests\Support\FakeControlCenter;
use Odkey\Laravel\Tests\Support\User;

beforeEach(function () {
    $this->center = FakeControlCenter::install();
    $this->relay = $this->center->relay;
    siteConfig(['service' => ['id' => null, 'name' => 'Test App', 'key' => null]]);
    $this->user = person('Ana');
    $this->admin = person('Rui');
});

/** The SDK reads its configuration once, when it is made. */
function siteConfig(array $odkey = []): void
{
    config(['odkey' => $odkey + ['control_center_url' => FakeControlCenter::URL] + config('odkey')]);
    app()->forgetInstance(\Odkey\Laravel\Odkey::class);
    Odkey::clearResolvedInstances();
}

function person(string $name): User
{
    return User::create(['name' => $name, 'email' => strtolower($name).'@example.invalid', 'password' => 'x']);
}

function installApp(): void
{
    test()->artisan('odkey:install', ['code' => test()->center->newCode()])->assertSuccessful();
    siteConfig();
}

/** Registers someone and links a phone of theirs. All the phones in these tests share one key. */
function ready(User $user): OdkeyDevice
{
    Odkey::registerPerson($user);
    $session = Odkey::startLink($user);
    test()->relay->scan($session->url);

    return Odkey::completeLink($user, $session->code);
}

/** Runs something an administrator has to approve: asks, approves on the phone, runs it again. */
function approved(Closure $do): mixed
{
    try {
        $do();
    } catch (ApprovalRequired $e) {
        test()->relay->decide($e->approval->id, 'approved');

        return $do();
    }
    throw new RuntimeException('expected ApprovalRequired');
}

function openWindow(User $user, string $action = 'billing.admin'): OdkeyApproval
{
    return approved(fn () => Odkey::authorize($user, $action, [], 'Do it', 'window', 3600));
}

// Installing

it('installs with a code: the key is made here, kept encrypted and never shown', function () {
    $code = $this->center->newCode();
    $this->artisan('odkey:install', ['code' => $code])
        ->expectsOutputToContain('Name from the Control Center')
        ->doesntExpectOutputToContain(substr($code, -20))
        ->assertSuccessful();
    siteConfig();

    $stored = DB::table('odkey_identities')->sole();
    $identity = OdkeyIdentity::sole();
    expect($stored->private_key)->not->toContain($identity->private_key)
        ->and(base64_decode($identity->private_key))->toContain('PRIVATE KEY')
        ->and($identity->toArray())->not->toHaveKeys(['private_key', 'subject_secret']);
    foreach ($this->center->calls as $call) {
        expect($call->body())->not->toContain($identity->private_key)->not->toContain($identity->subject_secret);
    }

    ready($this->user);
    expect($this->relay->lastQr['service'])->id->toBe(FakeControlCenter::SERVICE)->name->toBe('Name from the Control Center');
});

it('keeps the same key when the answer gets lost, so the same code works again', function () {
    $code = $this->center->newCode();
    $this->center->losesAnswers = true;
    $this->artisan('odkey:install', ['code' => $code])->expectsOutputToContain('the code still works')->assertFailed();
    siteConfig();
    expect(Odkey::isConnected())->toBeFalse();

    $this->center->losesAnswers = false;
    $this->artisan('odkey:install', ['code' => $code])->assertSuccessful();
    siteConfig();
    expect(Odkey::isConnected())->toBeTrue()->and(OdkeyIdentity::count())->toBe(1);
});

it('says what is wrong with a code, without showing it', function (array $answer, string $says) {
    $this->center->answers = $answer;
    $this->artisan('odkey:install', ['code' => $this->center->newCode()])->expectsOutputToContain($says)->assertFailed();
    siteConfig();
    expect(Odkey::isConnected())->toBeFalse();
})->with([
    [[['error' => 'code_expired'], 410], 'more than an hour old'],
    [[['error' => 'code_used'], 409], 'already used'],
    [[['error' => 'key_mismatch'], 409], 'a key never changes'],
    [[['error' => 'wrong_relay'], 422], 'another relay'],
    [['<html>', 200], 'unexpected_answer'],
    [['', 302, ['Location' => 'https://elsewhere.test']], 'answered 302'],
]);

it('refuses a code for another service, and something that is not a code', function () {
    $this->artisan('odkey:install', ['code' => 'svc-x.short'])->assertFailed();
    siteConfig(['service' => ['id' => 'svc-mine', 'name' => 'x', 'key' => ServiceKey::generate()[0]]]);
    $this->artisan('odkey:install', ['code' => $this->center->newCode()])->expectsOutputToContain('svc-mine')->assertFailed();

    expect($this->center->calls)->toBeEmpty()->and(OdkeyIdentity::count())->toBe(0);
});

it('fails closed when APP_KEY changed', function () {
    installApp();
    ready($this->user);
    DB::table('odkey_identities')->update(['private_key' => encrypt('x').'broken']);
    siteConfig();

    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(OdkeyNotConfigured::class, 'APP_PREVIOUS_KEYS');
});

it('takes the name from the Control Center on deploy, and a deploy does not fail because the Control Center is down', function () {
    installApp();
    $this->center->name = 'Renamed';
    $this->artisan('odkey:register')->expectsOutputToContain('Renamed')->assertSuccessful();
    expect(OdkeyIdentity::sole()->name)->toBe('Renamed');

    $this->center->down = true;
    $this->artisan('odkey:register')->assertSuccessful();
});

it('moves an app that already had phones, keeping its key and its links', function () {
    [$key] = ServiceKey::generate();
    $old = ['service' => ['id' => FakeControlCenter::SERVICE, 'name' => 'Old name', 'key' => $key]];
    siteConfig(['control_center_url' => null] + $old);
    Odkey::register();
    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url);
    $device = Odkey::completeLink($this->user, $session->code);
    $subject = $this->relay->lastQr['subject'];

    siteConfig(['control_center_url' => FakeControlCenter::URL] + $old);
    $this->artisan('odkey:install', ['code' => $this->center->newCode()])->expectsOutputToContain('odkey:register-linked')->assertSuccessful();
    siteConfig();
    // Between the two commands everything goes on.
    openWindow($this->user, 'before.registering');

    $this->artisan('odkey:register-linked')->assertSuccessful();
    $this->artisan('odkey:register-linked')->assertSuccessful();

    expect(array_keys($this->center->people))->toBe([$subject])
        ->and($this->center->people[$subject]['revision'])->toBe(1)
        ->and(OdkeyIdentity::sole()->private_key)->toBeNull()
        ->and($device->fresh()->isActive())->toBeTrue();
    openWindow($this->user, 'after.registering');
});

// Registering

it('links only someone registered, and only once the relay knows', function () {
    installApp();
    $reason = fn () => rescue(fn () => Odkey::startLink($this->user) && false, fn ($e) => $e->reason, false);

    expect($reason())->toBe('not_registered')
        ->and(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(NoDeviceLinked::class);

    $this->center->relayState = 'pending';
    Odkey::registerPerson($this->user);
    expect($reason())->toBe('pending');
    $this->actingAs($this->user)->postJson('/odkey/links')->assertForbidden()->assertJson(['error' => 'odkey_access_blocked', 'reason' => 'pending']);
    $this->getJson('/odkey/person')->assertOk()->assertJson(['ready' => false, 'reason' => 'pending']);

    $this->center->relayState = 'applied';
    $this->getJson('/odkey/person')->assertExactJson(['ready' => true]);
    $this->postJson('/odkey/links')->assertOk()->assertJsonStructure(['svg', 'code']);
});

it('says there is no seat, changes nothing, and does not take one later by itself', function () {
    installApp();
    $this->center->limit = 1;
    Odkey::registerPerson($this->admin);

    expect(fn () => Odkey::registerPerson($this->user))->toThrow(function (NoSeatAvailable $e) {
        expect($e)->limit->toBe(1)->used->toBe(1);
    });
    expect(Odkey::person($this->user))->state->toBe('new')->pending->toBeFalse()->last_error->toBe('no_seat');

    Odkey::cancelPerson($this->admin);
    $this->travel(1)->hours();
    Odkey::sync();
    expect($this->center->used())->toBe(0);

    expect(Odkey::registerPerson($this->user)->isRegistered())->toBeTrue();
});

it('registers with the Control Center down as soon as it is back, with the same order', function () {
    installApp();
    $this->center->losesAnswers = true;

    // The Control Center took it and the answer got lost.
    expect(Odkey::registerPerson($this->user))->pending->toBeTrue()->state->toBe('new');
    Odkey::registerPerson($this->user);

    $this->center->losesAnswers = false;
    $this->travel(2)->minutes();
    expect(Odkey::sync())->toBe(0)
        ->and(Odkey::person($this->user))->state->toBe('registered')->revision->toBe(1)
        ->and($this->center->used())->toBe(1);
});

it('registers again, with a new order, someone whose seat went back', function () {
    installApp();
    $subject = Odkey::registerPerson($this->user)->subject;
    $this->center->people[$subject]['state'] = 'expired';
    $this->travel(8)->days();

    expect(fn () => Odkey::startLink($this->user))->toThrow(AccessBlocked::class);
    expect(Odkey::registerPerson($this->user)->revision)->toBe(2)
        ->and($this->center->people[$subject]['state'])->toBe('registered');
    Odkey::startLink($this->user);
});

// Cancelling

it('cancels at once with the Control Center down, and gives the seat back when it returns', function () {
    installApp();
    $device = ready($this->user);
    openWindow($this->user);
    $this->center->down = true;
    $this->relay->down = true;

    expect(Odkey::cancelPerson($this->user))->state->toBe('cancelled')->pending->toBeTrue();

    expect(Odkey::granted($this->user, 'billing.admin', [], 'window'))->toBeFalse()
        ->and(fn () => Odkey::authorize($this->user, 'billing.admin', [], 'x', 'window'))->toThrow(AccessBlocked::class)
        ->and(fn () => Odkey::startLink($this->user))->toThrow(AccessBlocked::class)
        ->and($device->fresh()->isActive())->toBeFalse()
        ->and($this->center->used())->toBe(1);

    $this->center->down = $this->relay->down = false;
    $this->travel(2)->minutes();
    $this->artisan('odkey:sync')->assertSuccessful();
    expect($this->center->used())->toBe(0)->and(Odkey::person($this->user)->pending)->toBeFalse();
});

it('never calls the relay to cancel', function () {
    installApp();
    ready($this->user);
    Http::fake(fn (Request $request) => str_starts_with($request->url(), FakeControlCenter::URL) ? $this->center->handle($request) : throw new RuntimeException('called the relay'));

    Odkey::cancelPerson($this->user);
    expect(OdkeyDevice::where('unlink_pending', true)->count())->toBe(0);
});

it('blocks a protected route for someone cancelled, with the reason', function () {
    installApp();
    ready($this->user);
    Odkey::cancelPerson($this->user);
    Route::post('/refund', fn () => 'done')->middleware('odkey.approve:order.refund');

    $this->actingAs($this->user)->postJson('/refund')->assertForbidden()->assertJson(['error' => 'odkey_access_blocked', 'reason' => 'cancelled']);
});

it('links nothing with a QR from before the person was cancelled, not even after registering again', function () {
    installApp();
    Odkey::registerPerson($this->user);
    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url);
    Odkey::cancelPerson($this->user);
    Odkey::registerPerson($this->user);

    expect(fn () => Odkey::completeLink($this->user, $session->code))->toThrow(AccessBlocked::class)
        ->and(Odkey::hasDevice($this->user))->toBeFalse()
        ->and(collect($this->relay->links)->every(fn ($link) => $link['revoked']))->toBeTrue();
});

it('waits longer after each failure, honours Retry-After, and reports only what lasts', function () {
    installApp();
    Exceptions::fake();
    $this->center->answers = [['error' => 'too_many_requests'], 429, ['Retry-After' => '600']];
    Odkey::cancelPerson($this->user);
    $calls = count($this->center->calls);

    $this->travel(9)->minutes();
    Odkey::sync();
    expect($this->center->calls)->toHaveCount($calls);
    Exceptions::assertNothingReported();

    $this->travel(2)->minutes();
    Odkey::sync();
    expect($this->center->calls)->toHaveCount($calls + 1);
    Exceptions::assertReported(ControlCenterError::class);
});

it('reports a refused signature at once, and keeps the order', function () {
    installApp();
    Exceptions::fake();
    $this->center->answers = [['error' => 'timestamp_out_of_window'], 401];

    expect(Odkey::cancelPerson($this->user)->pending)->toBeTrue();
    Exceptions::assertReported(ControlCenterError::class);
    expect(fn () => Odkey::registerPerson($this->admin))->toThrow(ControlCenterError::class);
});

it('gives a higher number when this database came from a backup', function () {
    installApp();
    $subject = Odkey::registerPerson($this->user)->subject;
    // Orders this database no longer remembers.
    $this->center->people[$subject] = ['state' => 'registered', 'revision' => 9, 'link_by' => null];

    expect(Odkey::cancelPerson($this->user))->revision->toBe(10)->pending->toBeFalse()
        ->and($this->center->people[$subject])->state->toBe('removed')->revision->toBe(10);
});

it('keeps the day to link a phone by in the timezone of the app', function (string $timezone) {
    config(['app.timezone' => $timezone]);
    date_default_timezone_set($timezone);
    $this->freezeSecond();
    installApp();
    $person = Odkey::registerPerson($this->user);

    expect($person->fresh()->link_by->getTimestamp())->toBe(now()->addDays(7)->getTimestamp());
})->with(['Asia/Tokyo', 'America/Sao_Paulo'])->after(fn () => date_default_timezone_set('UTC'));

it('gives the next number when this one was used for the other state', function () {
    installApp();
    $subject = Odkey::registerPerson($this->user)->subject;
    $this->center->people[$subject]['revision'] = 2;

    expect(Odkey::cancelPerson($this->user))->revision->toBe(3)->pending->toBeFalse()
        ->and($this->center->people[$subject]['state'])->toBe('removed');
});

it('never gives up on a cancellation, even when the Control Center refuses it', function () {
    installApp();
    Odkey::registerPerson($this->user);
    Exceptions::fake();
    $this->center->answers = [['error' => 'service_not_found'], 404];
    expect(Odkey::cancelPerson($this->user))->pending->toBeTrue()->state->toBe('cancelled');
    Exceptions::assertReported(ControlCenterError::class);

    $this->center->answers = null;
    $this->travel(1)->minutes();
    expect(Odkey::sync())->toBe(0)->and($this->center->used())->toBe(0);
});

it('ignores the answer to an order that a newer one replaced', function () {
    installApp();
    // While the registration is on its way, an administrator cancels the person.
    $cancelled = false;
    Http::swap(new Factory);
    Http::fake(function (Request $request) use (&$cancelled) {
        $answer = $this->center->handle($request);
        if (! $cancelled && $request->method() === 'PUT') {
            $cancelled = true;
            Odkey::cancelPerson($this->user);
        }

        return $answer;
    });
    siteConfig();
    Odkey::registerPerson($this->user);

    expect(Odkey::person($this->user))->state->toBe('cancelled')->pending->toBeFalse()
        ->and($this->center->used())->toBe(0);
});

// Nothing outside this app lifts a protection

it('keeps the protection whatever the Control Center or the relay says', function (string $state) {
    installApp();
    ready($this->user);
    $subject = Odkey::person($this->user)->subject;
    $this->center->people[$subject]['state'] = $state;
    Odkey::refreshPerson($this->user);

    expect(Odkey::person($this->user)->state)->toBe('registered')
        ->and(Odkey::granted($this->user, 'x.y', []))->toBeFalse()
        ->and(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(ApprovalRequired::class);
})->with(['removed', 'expired', 'released', 'not_required']);

it('treats a refusal of the relay as final, and forgets no phone', function (string $error) {
    installApp();
    $device = ready($this->user);
    try {
        Odkey::authorize($this->user, 'x.waiting', [], 'x');
    } catch (ApprovalRequired $e) {
        $waiting = $e->approval;
    }
    $this->relay->refuses = $error;

    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(function (AccessBlocked $e) use ($error) {
        expect($e->reason)->toBe($error);
    });
    expect($device->fresh()->isActive())->toBeTrue()
        ->and(Odkey::refresh($waiting)->status)->toBe('expired')
        ->and(OdkeyApproval::where('action', 'x.y')->count())->toBe(0);
})->with(['service_suspended', 'person_not_allowed']);

// Not requiring a phone

it('stops requiring a phone only with an administrator\'s approval on a phone', function () {
    installApp();
    ready($this->user);
    ready($this->admin);

    expect(fn () => Odkey::stopRequiring($this->user, by: $this->admin))->toThrow(ApprovalRequired::class);
    expect(Odkey::person($this->user)->state)->toBe('registered');
    expect($this->relay->open($this->relay->latestRequest()))->action->toBe('odkey.person.release')->summary->toContain('ana@example.invalid');

    $this->relay->decide($this->relay->latestRequest()['id'], 'approved');
    Odkey::stopRequiring($this->user, by: $this->admin);

    $approval = Odkey::authorize($this->user, 'order.refund', [], 'x');
    expect($approval)->status->toBe('not_required')->exists->toBeFalse()
        ->and($approval->toPublicArray()['status'])->toBe('not_required')
        ->and(Odkey::granted($this->user, 'order.refund', []))->toBeTrue()
        ->and($this->center->used())->toBe(1)
        // One approval, one person.
        ->and(fn () => Odkey::stopRequiring($this->user, by: $this->admin))->toThrow(ApprovalRequired::class);
});

it('takes no approval from an administrator who has no phone, was released or was cancelled', function () {
    installApp();
    ready($this->user);
    expect(fn () => Odkey::stopRequiring($this->user, by: $this->admin))->toThrow(NoDeviceLinked::class);

    ready($this->admin);
    approved(fn () => Odkey::stopRequiring($this->admin, by: $this->admin));
    expect(fn () => Odkey::stopRequiring($this->user, by: $this->admin))->toThrow(NoDeviceLinked::class)
        ->and(fn () => Odkey::replacePhone($this->user, by: $this->admin))->toThrow(NoDeviceLinked::class);

    Odkey::cancelPerson($this->admin);
    expect(fn () => Odkey::stopRequiring($this->user, by: $this->admin))->toThrow(AccessBlocked::class)
        ->and(Odkey::person($this->user)->state)->toBe('registered');
});

it('requires a phone again from someone released, once there is a seat', function () {
    installApp();
    ready($this->user);
    ready($this->admin);
    approved(fn () => Odkey::stopRequiring($this->user, by: $this->admin));
    $this->center->limit = 1;

    // Refused: what applied before still does.
    expect(fn () => Odkey::registerPerson($this->user))->toThrow(NoSeatAvailable::class);
    expect(Odkey::person($this->user)->state)->toBe('released');

    $this->center->limit = 2;
    Odkey::registerPerson($this->user);
    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(NoDeviceLinked::class);
});

// A lost phone

it('replaces a lost phone: an administrator approves, the old one stops, the seat stays', function () {
    installApp();
    $lost = ready($this->user);
    openWindow($this->user);
    ready($this->admin);
    $calls = count($this->center->calls);

    approved(fn () => Odkey::replacePhone($this->user, by: $this->admin));

    expect($lost->fresh())->isActive()->toBeFalse()->unlink_pending->toBeFalse()
        ->and($this->relay->links[$lost->link_id]['revoked'])->toBeTrue()
        ->and(Odkey::granted($this->user, 'billing.admin', [], 'window'))->toBeFalse()
        ->and($this->center->calls)->toHaveCount($calls)
        ->and($this->center->used())->toBe(2);

    // A new QR, with nobody else to approve it.
    $this->relay->iphoneId = 'iphone-new';
    expect(ready($this->user)->iphone_id)->toBe('iphone-new');
});

it('cuts the lost phone here even with the relay down, and tells the relay later', function () {
    installApp();
    $lost = ready($this->user);
    $this->relay->down = true;
    $this->artisan('odkey:person', ['do' => 'new-phone', 'id' => $this->user->id, '--model' => User::class])->assertSuccessful();

    expect($lost->fresh())->isActive()->toBeFalse()->unlink_pending->toBeTrue();
    $this->relay->down = false;
    expect(Odkey::sync())->toBe(0)
        ->and($this->relay->links[$lost->link_id]['revoked'])->toBeTrue();
});

it('links nothing with a QR the lost phone had approved before it was cut', function () {
    installApp();
    ready($this->user);
    $session = approved(fn () => Odkey::startLink($this->user));
    $this->relay->iphoneId = 'iphone-thief';
    $this->relay->scan($session->url);
    Odkey::cutPhones($this->user);

    expect(fn () => Odkey::completeLink($this->user, $session->code))->toThrow(AccessBlocked::class)
        ->and(Odkey::hasDevice($this->user))->toBeFalse();
});

it('links nothing with a code made for an approval of a phone cut just then', function () {
    installApp();
    ready($this->user);
    $asked = rescue(fn () => Odkey::startLink($this->user), fn (ApprovalRequired $e) => $e->approval, report: false);
    $this->relay->decide($asked->id, 'approved');
    Odkey::refresh($asked);
    // An administrator cuts it between the read of its approval and the code.
    $cut = null;
    OdkeyApproval::retrieved(function () use (&$cut) {
        $cut ??= Odkey::cutPhones($this->user);
    });
    $session = Odkey::startLink($this->user);
    OdkeyApproval::flushEventListeners();
    $this->relay->iphoneId = 'iphone-thief';
    $this->relay->scan($session->url);

    expect($cut)->toBe(1)
        ->and(fn () => Odkey::completeLink($this->user, $session->code))->toThrow(AccessBlocked::class)
        ->and(Odkey::hasDevice($this->user))->toBeFalse();
});

it('keeps the new link of a phone that was cut with the relay down', function () {
    installApp();
    $phone = ready($this->user);
    $this->relay->down = true;
    Odkey::cutPhones($this->user);
    expect($phone->fresh()->unlink_pending)->toBeTrue();
    $this->relay->down = false;

    $again = ready($this->user);
    expect($again->id)->toBe($phone->id)->and($again->fresh())->isActive()->toBeTrue()->unlink_pending->toBeFalse()
        ->and(Odkey::sync())->toBe(0)
        ->and($this->relay->links[$again->link_id]['revoked'])->toBeFalse();
});

it('keeps the new link of a phone linked again while the relay is told of another', function () {
    installApp();
    $first = ready($this->user);
    $second = ready($this->admin);
    $this->relay->down = true;
    Odkey::cutPhones($this->user);
    Odkey::cutPhones($this->admin);
    $this->relay->down = false;
    $this->relay->meanwhile = function (string $call) use ($first, $second) {
        if ($call === 'DELETE /v1/service-links/'.$first->link_id) {
            $second->fresh()->update(['unlink_pending' => false, 'revoked_at' => null]);
        }
    };
    Odkey::sync();

    expect($this->relay->links[$first->link_id]['revoked'])->toBeTrue()
        ->and($this->relay->links[$second->link_id]['revoked'])->toBeFalse();
});

it('ends at once what waits on any phone of someone cancelled or cut', function (Closure $end) {
    installApp();
    ready($this->user);
    approved(fn () => Odkey::startLink($this->user));
    $this->relay->iphoneId = 'iphone-second';
    ready($this->user);
    $window = openWindow($this->user);
    $asked = rescue(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'), fn (ApprovalRequired $e) => $e->approval, report: false);
    expect($asked->requests()->count())->toBe(2);
    $end->call($this);

    expect($asked->fresh()->status)->toBe('expired')->and($window->fresh()->status)->toBe('expired')
        ->and($asked->requests()->whereNull('ended_at')->count())->toBe(0);
})->with([
    'cancelled' => [fn () => Odkey::cancelPerson($this->user)],
    'cut' => [fn () => Odkey::cutPhones($this->user)],
]);

it('ends at once what waits on the only phone of someone cancelled or cut', function (Closure $end) {
    installApp();
    ready($this->user);
    $asked = rescue(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'), fn (ApprovalRequired $e) => $e->approval, report: false);
    expect($asked->requests()->count())->toBe(0);
    $end->call($this);

    expect($asked->fresh()->status)->toBe('expired');
})->with([
    'cancelled' => [fn () => Odkey::cancelPerson($this->user)],
    'cut' => [fn () => Odkey::cutPhones($this->user)],
]);

it('replaces no phone in an app that is not in the Control Center', function () {
    siteConfig(['service' => ['id' => 'svc-old', 'name' => 'Old', 'key' => ServiceKey::generate()[0]]]);
    Odkey::register();
    linkPhone($this);

    expect(fn () => Odkey::replacePhone($this->user, by: $this->admin))->toThrow(OdkeyNotConfigured::class)
        ->and(Odkey::hasDevice($this->user))->toBeTrue();
    $this->artisan('odkey:person', ['do' => 'new-phone', 'id' => $this->user->id, '--model' => User::class])->assertFailed();
    expect(Odkey::hasDevice($this->user))->toBeTrue();
});

it('registers and cancels from the server, for the first administrator', function () {
    installApp();
    $run = fn (string $do, int $id) => $this->artisan('odkey:person', ['do' => $do, 'id' => $id, '--model' => User::class]);
    $run('register', $this->admin->id)->assertSuccessful();
    expect(Odkey::person($this->admin)->isRegistered())->toBeTrue();
    $run('cancel', $this->admin->id)->assertSuccessful();
    expect(Odkey::person($this->admin)->isCancelled())->toBeTrue();
    $run('release', $this->admin->id)->assertFailed();
    // Saying a phone was cut when none was would leave a stolen one working.
    $run('new-phone', $this->admin->id)->expectsOutputToContain('nothing was cut')->assertFailed();
    $run('register', 999)->assertFailed();
});

it('replaces the identity only when told to, and starts the links over', function () {
    installApp();
    $device = ready($this->user);
    $before = Odkey::subject($this->user);
    $other = 'svc-another.'.bin2hex(random_bytes(20));
    $this->artisan('odkey:install', ['code' => $other])->expectsOutputToContain('--force')->assertFailed();

    $this->center->answers = [['service' => ['id' => 'svc-another', 'name' => 'Another', 'status' => 'active'], 'seats' => ['limit' => null, 'used' => 0], 'relay_state' => 'pending'], 200];
    $this->artisan('odkey:install', ['code' => $other, '--force' => true])->assertSuccessful();
    siteConfig();

    expect(app(\Odkey\Laravel\Odkey::class)->serviceId())->toBe('svc-another')
        ->and($device->fresh()->isActive())->toBeFalse()
        ->and(Odkey::person($this->user))->pending->toBeTrue()->order_state->toBe('registered')
        // Registered under the name its next QR carries, or the relay would refuse the phone.
        ->and(Odkey::person($this->user)->subject)->toBe(Odkey::subject($this->user))->not->toBe($before);
});

// Apps not in the Control Center

it('leaves an app that is not in the Control Center as it was, migrated or not', function (bool $migrated) {
    if (! $migrated) {
        Schema::drop('odkey_people');
        Schema::drop('odkey_identities');
        Schema::table('odkey_devices', fn ($table) => $table->dropColumn('unlink_pending'));
    }
    siteConfig(['service' => ['id' => 'svc-old', 'name' => 'Old', 'key' => ServiceKey::generate()[0]]]);
    Odkey::register();
    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url);
    $device = Odkey::completeLink($this->user, $session->code);
    openWindow($this->user);
    $this->actingAs($this->user)->getJson('/odkey/person')->assertExactJson(['ready' => true]);
    $this->artisan('odkey:register')->assertSuccessful();
    $this->artisan('odkey:sync')->assertSuccessful();
    approved(fn () => Odkey::unlink($this->user, $device) ?? true);

    expect($this->center->calls)->toBeEmpty()
        ->and($migrated ? OdkeyPerson::count() : 0)->toBe(0)
        ->and(fn () => Odkey::registerPerson($this->user))->toThrow(OdkeyNotConfigured::class)
        ->and(syncTask()->filtersPass(app()))->toBeFalse();
    if (! $migrated) {
        $this->artisan('odkey:install', ['code' => $this->center->newCode()])->expectsOutputToContain('migrate')->assertFailed();
    }
})->with([true, false]);

it('uses the ODKey Control Center unless told otherwise, and syncs by itself once installed', function () {
    expect((require __DIR__.'/../../config/odkey.php')['control_center_url'])->toBe('https://app.odkey.dev');
    installApp();
    expect(syncTask()->filtersPass(app()))->toBeTrue();
});

it('keeps someone cancelled blocked when a deploy loses the address of the Control Center', function () {
    installApp();
    Odkey::registerPerson($this->user);
    Odkey::registerPerson($this->admin);
    Odkey::cancelPerson($this->user);
    siteConfig(['control_center_url' => '']);
    Exceptions::fake();

    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(AccessBlocked::class)
        ->and(fn () => Odkey::startLink($this->user))->toThrow(AccessBlocked::class)
        ->and(Odkey::cancelPerson($this->admin))->state->toBe('cancelled')->pending->toBeTrue();
});

function syncTask(): Event
{
    return collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'odkey:sync'));
}

// What developers and their agents read

it('says after installing that people scan on a page of this app', function () {
    $this->artisan('odkey:install', ['code' => $this->center->newCode()])
        ->expectsOutputToContain('Nobody scans anything on odkey\'s site')
        ->expectsOutputToContain('registerPerson')
        ->expectsOutputToContain('<x-odkey::devices />')
        ->assertSuccessful();
});

it('has a README whose screen for administrators works as it is', function () {
    installApp();
    $block = fn (string $first) => Str::betweenFirst(file_get_contents(__DIR__.'/../../README.md'), "```php\n$first\n", "\n```");
    class_exists('App\Models\User') || class_alias(User::class, 'App\Models\User');
    eval($block('// app/Http/Controllers/OdkeyPeopleController.php'));
    Route::middleware('web')->group(fn () => eval($block('// routes/web.php')));
    Gate::define('manage-users', fn (User $user) => $user->is($this->admin));

    $this->actingAs($this->user)->postJson("/users/{$this->user->id}/odkey")->assertForbidden();
    $this->actingAs($this->admin)->postJson("/users/{$this->user->id}/odkey")->assertOk()->assertExactJson(['state' => 'registered', 'pending' => false]);
    $phone = ready($this->user);

    $newPhone = "/users/{$this->user->id}/odkey/new-phone";
    $this->postJson($newPhone)->assertForbidden(); // the administrator has no phone yet
    ready($this->admin);
    $approval = $this->postJson($newPhone)->assertStatus(428)->json('approval.id');
    expect($phone->fresh()->revoked_at)->toBeNull();
    $this->relay->decide($approval, 'approved');
    $this->postJson($newPhone)->assertOk();
    expect(Odkey::hasDevice($this->user))->toBeFalse()->and(Odkey::person($this->user)->state)->toBe('registered');

    $this->deleteJson("/users/{$this->user->id}/odkey")->assertOk();
    expect(Odkey::person($this->user)->state)->toBe('cancelled');

    $this->center->limit = 0;
    $this->postJson('/users/'.person('Eva')->id.'/odkey')->assertStatus(409);
});

it('gives coding agents the same instructions, as they are written', function () {
    expect(Blade::render(file_get_contents(__DIR__.'/../../resources/boost/guidelines/core.blade.php')))
        ->toContain('Never send anyone to odkey\'s site', '`<x-odkey::devices />`', 'Odkey::registerPerson($user)')
        ->not->toContain('verbatim', 'data-odkey-devices');
});

// The contract's examples

it('signs, sends and understands the contract examples', function () {
    $examples = json_decode(file_get_contents(__DIR__.'/../../../../docs/console-contract/examples.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($examples['proofs'] as $proof) {
        expect(Wire::registration($proof['relay'], $proof['service_id'], $examples['public_keys'][$proof['key']]))->toBe($proof['signed_text']);
    }

    installApp();
    $checked = 0;
    foreach (collect($examples['scenarios'])->where('server', 'console') as $scenario) {
        foreach ($scenario['steps'] as $step) {
            $request = $step['request'];
            if (! $step['text_matches']) {
                continue;
            }
            expect(Wire::call(Wire::audience('https://'.$examples['audiences']['console']), $request['method'], $request['uri'],
                $request['headers']['X-Odkey-Timestamp'], $request['headers']['X-Odkey-Nonce'], $request['body']))->toBe($step['signed_text']);
            if ($request['method'] !== 'PUT') {
                continue;
            }

            // The SDK about to give this same order.
            $order = json_decode($request['body'], true);
            OdkeyPerson::query()->delete();
            OdkeyPerson::create(['owner_type' => $this->user->getMorphClass(), 'owner_id' => $this->user->id,
                'subject' => basename($request['uri']), 'revision' => $order['revision'] - 1, 'state' => 'cancelled']);
            $this->center->answers = [$step['response']['json'], $step['response']['status']];
            $this->center->calls = [];
            $give = fn () => $order['state'] === 'registered' ? Odkey::registerPerson($this->user) : Odkey::cancelPerson($this->user);

            match ($step['response']['json']['error'] ?? null) {
                'no_seat' => expect($give)->toThrow(NoSeatAvailable::class),
                'service_suspended' => expect($give)->toThrow(AccessBlocked::class),
                'invalid_signature' => expect($give)->toThrow(ControlCenterError::class),
                null => $give(),
            };
            expect($this->center->calls[0]->body())->toBe($request['body'])
                ->and(parse_url($this->center->calls[0]->url(), PHP_URL_PATH))->toBe($request['uri']);
            if (($step['response']['json']['result'] ?? 'stale') !== 'stale') {
                expect(Odkey::person($this->user))->pending->toBeFalse()->relay_state->toBe('pending')
                    ->control_center_state->toBe($order['state'])
                    ->state->toBe($order['state'] === 'registered' ? 'registered' : 'cancelled');
            }
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(10);
})->skip(! is_file(__DIR__.'/../../../../docs/console-contract/examples.json'), 'The contract is only in the repository of the relay.');
