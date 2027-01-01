<?php

use Illuminate\Cache\Repository;
use Illuminate\Cache\SessionStore;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyApprovalRequest;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Support\Wire;
use Odkey\Laravel\Tests\Support\FakePhone;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* A person with two phones: 'iphone-a', linked first, and 'iphone-b'. */

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    $this->relay->iphoneId = 'iphone-a';
    $this->a = linkPhone($this);
    $this->b = linkAnother($this, 'iphone-b');
});

/** Answers on a phone what waits there. */
function answerOn(string $phone, string $decision, mixed ...$how): void
{
    test()->relay->decide(test()->relay->requestOn($phone), $decision, ...$how);
}

/** Does this once, right after the nth query that starts with this text. */
function after(string $sql, Closure $do, int $nth = 1): void
{
    DB::listen(function (QueryExecuted $query) use (&$nth, $sql, $do) {
        if (str_starts_with($query->sql, $sql) && --$nth === 0) {
            $do();
        }
    });
}

/** The app removes a phone, as when an administrator cuts it or the relay says it is gone. */
function remove(OdkeyDevice $device): void
{
    (fn () => $this->revoke($device->fresh()))->call(app(\Odkey\Laravel\Odkey::class));
}

/** The first phone is linked again, which the other one approves. */
function linkFirstAgain(): void
{
    $test = test();
    allowLink($test);
    $test->relay->iphoneId = 'iphone-a';
    expect(linkPhone($test)->id)->toBe($test->a->id);
}

/** The SDK again, with a cache that has no locks. */
function withoutLocks(): void
{
    $cache = new Repository(new SessionStore(session()->driver()));
    app()->instance(\Odkey\Laravel\Odkey::class, new \Odkey\Laravel\Odkey(Http::getFacadeRoot(), $cache, app('encrypter'), config('odkey')));
    Odkey::clearResolvedInstances();
}

// Asking

it('asks each phone with a request of its own, and either can answer', function (string $phone, string $other) {
    $approval = ask($this, 'order.refund', ['id' => 1]);

    $requests = array_column($this->relay->requests, null, 'to');
    expect(array_keys($requests))->toEqualCanonicalizing(['iphone-a', 'iphone-b'])->and($requests)->toHaveCount(2)
        ->and($requests['iphone-a']['id'])->not->toBe($requests['iphone-b']['id'])
        ->and($requests['iphone-a']['nonce'])->not->toBe($requests['iphone-b']['nonce'])
        ->and($approval->id)->toBe($requests['iphone-b']['id']);
    foreach ($requests as $to => $request) {
        expect($this->relay->open($request))->action->toBe('order.refund')->payload_hash->toBe(Wire::payloadHash(['id' => 1]))
            // The other phone can't open it.
            ->and(fn () => $this->relay->open(['to' => $to === 'iphone-a' ? 'iphone-b' : 'iphone-a'] + $request))->toThrow(JsonException::class);
    }

    answerOn($phone, 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved')
        ->and($approval->device->iphone_id)->toBe($phone)
        ->and($this->relay->waitingOn($other))->toBe([]);
})->with([['iphone-a', 'iphone-b'], ['iphone-b', 'iphone-a']]);

it('links or removes a phone with the approval of any of them', function (Closure $do) {
    OdkeyApproval::query()->delete(); // the one that linked the second phone
    expect(fn () => $do->call($this))->toThrow(ApprovalRequired::class);
    answerOn('iphone-a', 'approved'); // the one linked last doesn't answer
    $do->call($this);

    expect(OdkeyApproval::sole()->device_id)->toBe($this->a->id);
})->with([
    'link another' => [fn () => expect(Odkey::startLink($this->user)->url)->toStartWith('odkey://')],
    'remove the other' => [function () {
        Odkey::unlink($this->user, $this->b);
        expect($this->b->fresh()->isActive())->toBeFalse();
    }],
]);

it('gives the app one approval to follow', function () {
    $this->actingAs($this->user);
    $first = ask($this, 'order.refund', ['id' => 1]);
    expect(ask($this, 'order.refund', ['id' => 1])->id)->toBe($first->id)->and($this->relay->requests)->toHaveCount(2)
        ->and(OdkeyApproval::where('action', 'order.refund')->count())->toBe(1);

    $seen = $this->getJson('/odkey/approvals/'.$first->id)->assertOk()->json();
    expect(array_keys($seen))->toBe(['id', 'action', 'summary', 'policy', 'status', 'expires_at', 'approved_until', 'device'])
        ->and($seen)->toMatchArray(['id' => $first->id, 'status' => 'pending', 'approved_until' => null, 'device' => null])
        ->and($first->toPublicArray()['device'])->toBeNull()
        // In PHP it is the first one asked until one answers.
        ->and($first->device->iphone_id)->toBe('iphone-b');

    $this->a->update(['name' => 'The old one']);
    answerOn('iphone-a', 'approved', 60);
    $this->getJson('/odkey/approvals/'.$first->id)->assertOk()->assertJson(['id' => $first->id, 'status' => 'approved', 'device' => 'The old one']);
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($first->id);
    $this->getJson('/odkey/approvals/'.$first->id)->assertOk()->assertJson(['id' => $first->id, 'status' => 'consumed', 'device' => 'The old one']);
});

it('says no phone while an answer is stored and the approval still waits', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
    expect($approval->requests()->whereNotNull('decision')->count())->toBe(1)
        ->and($approval->fresh()->toPublicArray())->toMatchArray(['status' => 'pending', 'device' => null]);
});

it('says no phone when none answered', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->travelTo($approval->expires_at->addSeconds(31));
    expect(Odkey::refresh($approval)->toPublicArray())->status->toBe('expired')->device->toBeNull();
});

it('does not ask a phone that can\'t open encrypted requests, and asks it once it can', function () {
    $this->relay->phone('iphone-b')->opensSealed = false;
    $this->b->update(['box_public_key' => null]);
    ask($this, 'order.refund', ['id' => 1]);
    expect(array_column($this->relay->requests, 'to'))->toBe(['iphone-a'])->and(OdkeyApprovalRequest::count())->toBe(0);

    $this->relay->phone('iphone-b')->opensSealed = true;
    // The one that waits stays as it is; the next one reaches both.
    ask($this, 'order.refund', ['id' => 1]);
    expect($this->relay->requests)->toHaveCount(1);
    ask($this, 'order.refund', ['id' => 2]);
    expect(array_column($this->relay->requests, 'to'))->toEqualCanonicalizing(['iphone-a', 'iphone-a', 'iphone-b']);
});

it('waits for the other phone when one could not be asked', function (string|array $instead, bool $inDoubt) {
    Exceptions::fake();
    $this->relay->insteadOf['iphone-b'] = $instead;
    $approval = ask($this, 'order.refund', ['id' => 1]);

    Exceptions::assertReportedCount(1);
    // One lookup and one call for each phone: nothing signed for the relay follows it elsewhere.
    expect($this->relay->calls)->toHaveCount(3);
    expect($approval->id)->toBe($this->relay->requestOn('iphone-a'))->and($approval->device->iphone_id)->toBe('iphone-a')
        ->and($approval->requests()->with('device')->get()->pluck('device.iphone_id')->all())->toEqualCanonicalizing($inDoubt ? ['iphone-a', 'iphone-b'] : [])
        ->and($this->b->fresh()->isActive())->toBeTrue();

    unset($this->relay->insteadOf['iphone-b']);
    answerOn('iphone-a', 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved');
})->with([
    'no answer' => ['nothing', true],
    'a failure' => [[['error' => 'down'], 503], true],
    'a page' => ['page', true],
    'a redirect' => [['', 302, ['Location' => 'https://elsewhere.test/v1/requests']], true],
    'refused' => [[['error' => 'sealed_not_supported'], 422], false],
    'too many' => [[['error' => 'too_many_requests'], 429], false],
]);

it('counts the answer of a phone that got the request although the app never knew', function () {
    $this->relay->insteadOf['iphone-b'] = 'lost';
    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($approval->id)->not->toBe($this->relay->requestOn('iphone-b'));

    answerOn('iphone-b', 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved')->and($approval->device->iphone_id)->toBe('iphone-b');
});

it('forgets a phone the relay no longer links when the request gets there, and asks the other', function () {
    $window = ask($this, 'billing.admin', [], 'window', 3600);
    answerOn('iphone-b', 'approved');
    Odkey::refresh($window);
    $this->relay->insteadOf['iphone-b'] = [['error' => 'recipient_not_linked'], 422];

    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($this->b->fresh()->isActive())->toBeFalse()->and($window->fresh()->status)->toBe('expired')
        ->and($approval->device->iphone_id)->toBe('iphone-a')->and($approval->requests()->count())->toBe(0);
});

it('says why nobody was asked, and leaves nothing waiting', function (Closure $given, string $exception, ?string $message) {
    $given->call($this);
    $before = OdkeyApproval::count();

    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow($exception, $message);
    expect(OdkeyApproval::count())->toBe($before)->and(OdkeyApprovalRequest::where('approval_id', '!=', '')->count())->toBe(0);
})->with([
    'every phone forgotten' => [function () {
        $this->relay->insteadOf = ['iphone-a' => [['error' => 'recipient_not_linked'], 422], 'iphone-b' => [['error' => 'recipient_not_linked'], 422]];
    }, NoDeviceLinked::class, null],
    'blocked, before one forgotten' => [function () {
        $this->relay->insteadOf = ['iphone-a' => [['error' => 'person_not_allowed'], 403], 'iphone-b' => [['error' => 'recipient_not_linked'], 422]];
    }, AccessBlocked::class, null],
    'blocked, before a failure' => [function () {
        $this->relay->insteadOf = ['iphone-a' => [['error' => 'service_suspended'], 403], 'iphone-b' => 'nothing'];
    }, AccessBlocked::class, null],
    'a failure, before one forgotten' => [function () {
        $this->relay->insteadOf = ['iphone-a' => [['error' => 'down'], 503], 'iphone-b' => [['error' => 'recipient_not_linked'], 422]];
    }, RelayError::class, 'answered 503: down'],
    'the sending, before the lookup' => [function () {
        $this->relay->insteadOf = ['iphone-a' => [['error' => 'first'], 500], 'iphone-b' => [['error' => 'second'], 500], 'links' => 'nothing'];
    }, RelayError::class, 'answered 500: second'],
    'the lookup, before the text about updating' => [function () {
        OdkeyDevice::query()->update(['box_public_key' => null]);
        $this->relay->insteadOf = ['links' => 'nothing'];
    }, RelayError::class, 'did not answer'],
    'a key that did not match, before the text about updating' => [function () {
        OdkeyDevice::query()->update(['box_public_key' => null]);
        $this->relay->phone('iphone-a')->relaySays = ['box_signature' => null];
        $this->relay->phone('iphone-b')->opensSealed = false;
    }, RelayError::class, 'did not match the phone'],
    'nobody can open it' => [function () {
        OdkeyDevice::query()->update(['box_public_key' => null]);
        $this->relay->phone('iphone-a')->opensSealed = $this->relay->phone('iphone-b')->opensSealed = false;
    }, RelayError::class, 'Update the odkey app on it, open it once and try again.'],
    'one forgotten, and the other can\'t open it' => [function () {
        $this->a->update(['box_public_key' => null]);
        $this->relay->phone('iphone-a')->opensSealed = false;
        $this->relay->unlinkOnPhone($this->b->link_id);
    }, RelayError::class, 'Update the odkey app on it, open it once and try again.'],
]);

it('shows no QR when one phone is forgotten and the other can\'t be asked', function () {
    OdkeyApproval::query()->delete();
    $this->relay->insteadOf = ['iphone-a' => 'nothing', 'iphone-b' => [['error' => 'recipient_not_linked'], 422]];

    expect(fn () => Odkey::startLink($this->user))->toThrow(RelayError::class);
    expect($this->a->fresh()->isActive())->toBeTrue()->and($this->b->fresh()->isActive())->toBeFalse();
});

it('keeps no approval and no request when storing them fails', function (string $table) {
    $before = OdkeyApproval::count();
    failOn('insert into "'.$table.'"');
    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow('The database went away.');
    expect(OdkeyApproval::count())->toBe($before)->and(OdkeyApprovalRequest::count())->toBe(0);

    // Pressing again asks again.
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved');
})->with(['odkey_approvals', 'odkey_approval_requests']);

it('waits as long as the phone with more time has', function () {
    $this->freezeSecond();
    $this->relay->phone('iphone-b')->decidesIn = 20;

    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($approval->expires_at->equalTo(now()->addSeconds(60)))->toBeTrue()
        ->and($approval->requests()->where('device_id', $this->b->id)->sole()->expires_at->equalTo(now()->addSeconds(20)))->toBeTrue();
});

it('does not ask a phone linked while an approval waits', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $waiting = count($this->relay->requests);
    $this->relay->iphoneId = 'iphone-c';
    linkPhone($this);
    expect(ask($this, 'order.refund', ['id' => 1])->id)->toBe($approval->id)->and($this->relay->requests)->toHaveCount($waiting);

    ask($this, 'order.refund', ['id' => 2]);
    expect($this->relay->waitingOn('iphone-c'))->toHaveCount(1);
});

// Who may sign

it('takes a denial signed with the checking key', function () {
    $this->relay->phone('iphone-a')->makeCallKey(1_800_000_000);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-a')->callKey);

    $this->actingAs($this->user)->getJson('/odkey/approvals/'.$approval->id)->assertOk()->assertJson(['status' => 'denied', 'device' => 'Test iPhone']);
    expect($approval->fresh()->device_id)->toBe($this->a->id);

    ask($this, 'order.refund', ['id' => 2]);
    answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-a')->callKey);
    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 2], 'Do it'))->toThrow(ApprovalDenied::class);
});

it('never takes an approval signed with the checking key', function () {
    $this->relay->phone('iphone-a')->makeCallKey(1_800_000_000);
    $this->relay->phone('iphone-b')->makeCallKey(1_800_000_000);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($this->a->fresh()->call_public_key)->not->toBeNull()->and($this->b->fresh()->call_public_key)->not->toBeNull();
    answerOn('iphone-a', 'approved', key: $this->relay->phone('iphone-a')->callKey);
    answerOn('iphone-b', 'approved', key: $this->relay->phone('iphone-b')->callKey);
    Exceptions::fake();

    expect(Odkey::refresh($approval)->status)->toBe('expired')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse()
        ->and(OdkeyApprovalRequest::whereNotNull('decision')->count())->toBe(0);
    Exceptions::assertReportedCount(2);
});

it('takes no denial that is not proven, or that is of something else', function (Closure $deny) {
    foreach (['iphone-a', 'iphone-b'] as $phone) {
        $this->relay->phone($phone)->makeCallKey(1_800_000_000);
    }
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $deny->call($this);
    Exceptions::fake();

    expect(Odkey::refresh($approval)->status)->toBe('pending');
    Exceptions::assertReported(RelayError::class);
    // The other phone still can.
    answerOn('iphone-b', 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved');
})->with([
    'signed by nobody it knows' => [fn () => answerOn('iphone-a', 'denied', key: FakePhone::newKey())],
    'signed by the other phone\'s deciding key' => [fn () => answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-b')->identityKey)],
    'signed by the other phone\'s checking key' => [fn () => answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-b')->callKey)],
    'signed by a checking key made after the request' => [fn () => answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-a')->makeCallKey(1_800_000_001)->callKey)],
    'of another app' => [fn () => answerOn('iphone-a', 'denied', answeredTo: 'svc-other', key: $this->relay->phone('iphone-a')->callKey)],
    'in the older text, which names no app' => [fn () => answerOn('iphone-a', 'denied', oldAnswer: true, key: $this->relay->phone('iphone-a')->callKey)],
    'of the request the other phone got' => [function () {
        // The checking key of A signs the request of B, and the relay hands it out as the answer to A's.
        $mine = $this->relay->requestOn('iphone-a');
        $theirs = $this->relay->requestOn('iphone-b');
        $this->relay->decide($theirs, 'denied', key: $this->relay->phone('iphone-a')->callKey);
        $this->relay->answers[$mine] = ['request_id' => $mine] + $this->relay->answers[$theirs];
        unset($this->relay->answers[$theirs]);
    }],
    'with the id of another request' => [function () {
        $mine = $this->relay->requestOn('iphone-a');
        answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-a')->callKey);
        $this->relay->answers[$mine]['request_id'] = $this->relay->requestOn('iphone-b');
    }],
    'with a signature that is a list' => [function () {
        $mine = $this->relay->requestOn('iphone-a');
        answerOn('iphone-a', 'denied', key: $this->relay->phone('iphone-a')->callKey);
        $this->relay->answers[$mine]['response_signature'] = ['x'];
    }],
]);

it('takes no answer from a phone removed while the relay was being read', function (string $decision) {
    $this->relay->phone('iphone-a')->makeCallKey(1_800_000_000);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', $decision, key: $decision === 'denied' ? $this->relay->phone('iphone-a')->callKey : null);
    $this->relay->meanwhile = fn (string $call) => $this->a->fresh()->update(['revoked_at' => now()]);

    expect(Odkey::refresh($approval)->status)->toBe('pending')->and(OdkeyApprovalRequest::whereNotNull('decision')->count())->toBe(0);
})->with(['approved', 'denied']);

it('does not read the request of a phone already removed', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    $mine = $approval->requests()->where('device_id', $this->a->id)->sole();
    $this->a->update(['revoked_at' => now()]);
    $this->relay->calls = [];

    expect(Odkey::refresh($approval)->status)->toBe('pending')->and($mine->fresh()->ended_at)->not->toBeNull()
        ->and($this->relay->calls)->toBe(["GET /v1/requests/{$approval->id}/response?wait=0"]);
});

// One outcome

it('counts the first answer, and nothing after it', function (string $first, string $then) {
    $this->relay->withdraws = false;
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', $first);
    Odkey::refresh($approval);
    answerOn('iphone-b', $then);
    $this->relay->calls = [];

    expect(Odkey::refresh($approval->fresh()))->status->toBe($first)->device_id->toBe($this->a->id)
        ->and($this->relay->calls)->toBe([]);
})->with([['approved', 'denied'], ['denied', 'approved']]);

it('takes the denial when it finds one and an approval together', function (string $approves, string $denies) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn($approves, 'approved');
    answerOn($denies, 'denied');

    expect(Odkey::refresh($approval))->status->toBe('denied')->approved_until->toBeNull()
        ->and($approval->device->iphone_id)->toBe($denies)
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
})->with([['iphone-a', 'iphone-b'], ['iphone-b', 'iphone-a']]);

it('takes the approval with less time when it finds two', function (int $a, int $b, string $phone) {
    $this->freezeSecond();
    $approval = ask($this, 'billing.admin', [], 'window', 300);
    answerOn('iphone-a', 'approved', $a);
    answerOn('iphone-b', 'approved', $b);

    expect(Odkey::refresh($approval)->approved_until->equalTo(now()->addSeconds(60)))->toBeTrue()
        ->and($approval->device->iphone_id)->toBe($phone);
})->with([[60, 300, 'iphone-a'], [300, 60, 'iphone-b']]);

it('runs the action once although every phone approved', function () {
    ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    answerOn('iphone-b', 'approved');

    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status)->toBe('consumed')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse()
        ->and(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow(ApprovalRequired::class);
});

it('goes on waiting for the other phone when one can\'t answer any more', function (string|array $instead) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->insteadOf['iphone-b'] = $instead;
    expect(Odkey::refresh($approval)->status)->toBe('pending')
        ->and($approval->requests()->where('device_id', $this->b->id)->sole()->ended_at)->not->toBeNull();

    answerOn('iphone-a', 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved');
})->with(['gone' => [[['error' => 'not_found'], 404]], 'expired' => [[['error' => 'request_expired'], 410]]]);

it('counts one phone\'s approval although the other can\'t be checked', function (string|array $instead) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    $this->relay->insteadOf['iphone-b'] = $instead;
    Exceptions::fake();

    expect(Odkey::refresh($approval)->status)->toBe('approved')->and($approval->device->iphone_id)->toBe('iphone-a');
    Exceptions::assertReportedCount(1);
})->with(['nothing', 'page', 'down' => [[['error' => 'down'], 503]]]);

it('keeps waiting for a phone that can\'t be checked, and takes its answer later', function (string|array $instead) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-b', 'approved');
    $this->relay->insteadOf = ['iphone-a' => [['error' => 'not_found'], 404], 'iphone-b' => $instead];
    expect(Odkey::refresh($approval)->status)->toBe('pending');

    unset($this->relay->insteadOf['iphone-b']);
    expect(Odkey::refresh($approval)->status)->toBe('approved');
})->with(['nothing', 'page', 'down' => [[['error' => 'down'], 503]]]);

it('expires only when no phone can answer any more', function () {
    $this->freezeSecond();
    $this->relay->phone('iphone-b')->decidesIn = 20;
    $approval = ask($this, 'order.refund', ['id' => 1]);

    $this->travel(50)->seconds();
    expect(Odkey::refresh($approval)->status)->toBe('pending')->and($approval->requests()->whereNull('ended_at')->count())->toBe(2);
    $this->travel(1)->seconds(); // 31 s after the time of B
    expect(Odkey::refresh($approval)->status)->toBe('pending')->and($approval->requests()->whereNull('ended_at')->sole()->device_id)->toBe($this->a->id);
    $this->travel(40)->seconds(); // and of A
    expect(Odkey::refresh($approval)->status)->toBe('expired');
});

it('uses an answer it had stored when it stopped, and gives no more time for that', function (string $decision) {
    $this->freezeSecond();
    $answered = now();
    $approval = ask($this, 'billing.admin', [], 'window', 120);
    answerOn('iphone-a', $decision);
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
    expect($approval->fresh()->status)->toBe('pending')->and($this->relay->answers)->toBe([]);

    $this->travel(25)->seconds();
    $this->relay->calls = [];
    $approval = Odkey::refresh($approval->fresh());
    expect($approval)->status->toBe($decision)->device_id->toBe($this->a->id)
        ->and($approval->decided_at->getTimestamp())->toBe($answered->getTimestamp())
        ->and($approval->approved_until?->getTimestamp())->toBe($decision === 'approved' ? $answered->getTimestamp() + 120 : null);
    expect(collect($this->relay->calls)->filter(fn ($call) => str_starts_with($call, 'GET')))->toHaveCount(1);
})->with(['approved', 'denied']);

it('loses no answer when two pages check at once, however slow the relay is', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    $other = null;
    $this->relay->meanwhile = function () use ($approval, &$other) {
        $this->relay->meanwhile = null;
        $this->travel(29)->seconds();
        $calls = count($this->relay->calls);
        $other = Odkey::refresh(OdkeyApproval::find($approval->id))->status;
        expect($this->relay->calls)->toHaveCount($calls);
    };

    expect(Odkey::refresh($approval)->status)->toBe('approved')->and($other)->toBe('pending');
});

it('never runs the action twice with a cache that has no locks', function () {
    withoutLocks();
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    answerOn('iphone-b', 'approved');
    $ran = 0;
    $this->relay->meanwhile = function () use (&$ran) {
        $this->relay->meanwhile = null;
        $ran += Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status === 'consumed' ? 1 : 0;
    };
    Odkey::refresh($approval);

    expect($ran)->toBe(1)->and($approval->status)->toBe('consumed')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
});

// Removing a phone

it('ends what a removed phone approved or could answer, and nothing else', function () {
    $byA = ask($this, 'billing.admin', [], 'window', 3600);
    answerOn('iphone-a', 'approved');
    Odkey::refresh($byA);
    $byB = ask($this, 'reports.admin', [], 'window', 3600);
    answerOn('iphone-b', 'approved');
    Odkey::refresh($byB);
    $waiting = ask($this, 'order.refund', ['id' => 1]);

    expect(fn () => Odkey::unlink($this->user, $this->b))->toThrow(ApprovalRequired::class);
    $this->relay->decide($this->relay->waitingOn('iphone-a')[1]['id'], 'approved');
    Odkey::unlink($this->user, $this->b);

    expect($byA->fresh()->status)->toBe('approved')->and($byB->fresh()->status)->toBe('expired')
        ->and($waiting->fresh()->status)->toBe('pending')
        ->and($waiting->requests()->whereNull('ended_at')->sole()->device_id)->toBe($this->a->id);
    // B was the first phone of this approval, and A goes on with it.
    answerOn('iphone-a', 'approved');
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($waiting->id);
});

it('expires at once what waited only for the phone removed', function (bool $invalid) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    // A can't answer any more.
    $invalid ? answerOn('iphone-a', 'approved', key: FakePhone::newKey()) : $this->relay->insteadOf['iphone-a'] = [['error' => 'not_found'], 404];
    Odkey::refresh($approval);
    expect($approval->status)->toBe('pending');

    $this->relay->insteadOf['iphone-b'] = [['error' => 'recipient_not_linked'], 422];
    unset($this->relay->insteadOf['iphone-a']);
    ask($this, 'order.other', []);
    expect($approval->fresh()->status)->toBe('expired');
})->with(['gone' => false, 'not valid' => true]);

it('expires at once what waited for the only phone, and its answer never counts again', function () {
    remove($this->b);
    OdkeyApproval::query()->delete();
    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($approval->requests()->count())->toBe(0);
    answerOn('iphone-a', 'approved');
    remove($this->a);
    expect($approval->fresh()->status)->toBe('expired');

    $this->relay->iphoneId = 'iphone-a';
    linkPhone($this);
    expect(Odkey::refresh($approval->fresh())->status)->toBe('expired')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
});

it('never brings back the answer of a phone that was cut when it is linked again', function (string $policy, Closure $cut) {
    $approval = ask($this, 'order.refund', ['id' => 1], $policy, 3600);
    answerOn('iphone-a', 'approved');
    $cut->call($this, $approval);
    expect(Odkey::granted($this->user, 'order.refund', ['id' => 1], $policy))->toBeFalse();
    linkFirstAgain();

    expect(ask($this, 'order.refund', ['id' => 1], $policy)->id)->toBe($approval->id)
        ->and($approval->fresh()->status)->toBe('pending')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1], $policy))->toBeFalse();
    // The other phone still can.
    $this->relay->decide($approval->id, 'approved');
    expect(Odkey::refresh($approval->fresh())->status)->toBe('approved')->and($approval->fresh()->device_id)->toBe($this->b->id);
})->with(['once', 'window'])->with([
    'after the app stopped halfway' => [function (OdkeyApproval $approval) {
        failOn('update "odkey_approvals"');
        expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
        remove($this->a);
    }],
    'before its answer is stored' => [function (OdkeyApproval $approval) {
        after('select * from "odkey_devices" where "odkey_devices"."id" in', fn () => remove($this->a), nth: 2);
        Odkey::refresh($approval);
        expect($this->a->fresh()->isActive())->toBeFalse();
    }],
    'before its answer is counted' => [function (OdkeyApproval $approval) {
        after('update "odkey_approval_requests"', fn () => remove($this->a));
        Odkey::refresh($approval);
        expect($this->a->fresh()->isActive())->toBeFalse();
    }],
]);

it('stores no answer of a phone cut and linked again while the relay was being read', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    after('select * from "odkey_devices" where "odkey_devices"."id" in', function () {
        remove($this->a);
        $this->a->fresh()->update(['revoked_at' => null]);
    }, nth: 2);

    expect(Odkey::refresh($approval)->status)->toBe('pending')
        ->and($approval->requests()->whereNotNull('decision')->count())->toBe(0);
});

it('takes the other phone\'s answer when the one it would count was cut meanwhile', function () {
    $approval = ask($this, 'billing.admin', [], 'window', 300);
    answerOn('iphone-a', 'approved', 60);
    answerOn('iphone-b', 'approved', 300);
    after('select * from "odkey_devices" where "odkey_devices"."id" in', fn () => remove($this->a), nth: 2);

    expect(Odkey::refresh($approval)->status)->toBe('approved')->and($approval->device->iphone_id)->toBe('iphone-b');
});

it('counts no answer of a phone that a server with the older package removed meanwhile', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    after('update "odkey_approval_requests"', fn () => $this->a->fresh()->update(['revoked_at' => now()]));

    expect(Odkey::refresh($approval)->status)->toBe('pending');
});

it('still says which phone answered what was settled before it was removed', function () {
    ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    $used = Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it');
    remove($this->a);

    expect($used->fresh()->toPublicArray())->toMatchArray(['status' => 'consumed', 'device' => 'Test iPhone']);
});

it('counts no answer of a phone cut and linked again before the approval is settled', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    after('update "odkey_approval_requests"', function () {
        remove($this->a);
        $this->a->fresh()->update(['revoked_at' => null]);
    });

    expect(Odkey::refresh($approval)->status)->toBe('pending');
});

it('takes a phone whose row was deleted while the relay was being read for one that did not answer', function (string $decision) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    // The approval's own row goes with the phone it names, so the other one is deleted.
    [$deleted, $other] = $approval->device_id === $this->a->id ? [$this->b, $this->a] : [$this->a, $this->b];
    answerOn($deleted->iphone_id, $decision);
    after('select * from "odkey_devices" where "odkey_devices"."id" in', fn () => $deleted->delete(), nth: 2);
    expect(Odkey::refresh($approval)->status)->toBe('pending');

    answerOn($other->iphone_id, 'approved');
    expect(Odkey::refresh($approval)->status)->toBe('approved')->and($approval->device_id)->toBe($other->id);
})->with(['approved', 'denied']);

it('takes a phone whose row was deleted after its answer was checked for one that did not answer', function (string $decision, bool $otherApproves) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    [$deleted, $other] = $approval->device_id === $this->a->id ? [$this->b, $this->a] : [$this->a, $this->b];
    answerOn($deleted->iphone_id, $decision);
    if ($otherApproves) {
        answerOn($other->iphone_id, 'approved');
    }
    $done = false;
    DB::beforeExecuting(function (string $query) use (&$done, $deleted) {
        if (! $done && str_starts_with($query, 'update "odkey_approval_requests"')) {
            $done = true;
            $deleted->delete();
        }
    });

    expect(Odkey::refresh($approval)->status)->toBe($otherApproves ? 'approved' : 'pending')->and($done)->toBeTrue();
})->with(['approved', 'denied'])->with(['the other waits' => false, 'the other approves' => true]);

it('locks the phone\'s row before it counts its answer, in one transaction', function (int $phones) {
    if ($phones === 1) {
        remove($this->b);
        OdkeyApproval::query()->delete();
    }
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    // SQLite has no row locks and leaves them out of its queries: this writes them down.
    $connection = DB::connection();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value)
        {
            return '/* lock */';
        }
    });
    $level = $connection->transactionLevel();
    $seen = [];
    DB::listen(function (QueryExecuted $query) use (&$seen, $level) {
        if (DB::transactionLevel() > $level) {
            $seen[] = $query->sql;
        }
    });
    Odkey::refresh($approval);

    expect($approval->status)->toBe('approved')
        ->and($seen[0])->toStartWith('select * from "odkey_devices"')->toEndWith('/* lock */')
        ->and(end($seen))->toStartWith('update "odkey_approvals"');
})->with([1, 2]);

it('stores a denial before an approval found with it', function (string $approves, string $denies) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn($approves, 'approved');
    answerOn($denies, 'denied');
    // The database goes away after the first answer.
    $stored = 0;
    DB::beforeExecuting(function (string $query) use (&$stored) {
        if (str_starts_with($query, 'update "odkey_approval_requests"') && ++$stored === 2) {
            throw new RuntimeException('The database went away.');
        }
    });

    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
    expect(Odkey::refresh($approval->fresh())->status)->toBe('denied');
})->with([['iphone-a', 'iphone-b'], ['iphone-b', 'iphone-a']]);

it('says denied, and asks nobody again, when it finds late a denial it had stored', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'denied');
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
    $this->travel(5)->minutes();

    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow(ApprovalDenied::class);
    expect(OdkeyApproval::where('action', 'order.refund')->count())->toBe(1);
    // Pressing again is asking again, as after any denial.
    expect(ask($this, 'order.refund', ['id' => 1])->id)->not->toBe($approval->id);
});

it('keeps an answer stored before the other phone was removed', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');

    $this->relay->insteadOf['iphone-b'] = [['error' => 'recipient_not_linked'], 422];
    ask($this, 'order.other', []);
    expect(Odkey::refresh($approval->fresh())->status)->toBe('approved');
});

it('takes no answer stored by a phone removed since', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'denied');
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');

    $this->relay->insteadOf['iphone-a'] = [['error' => 'recipient_not_linked'], 422];
    ask($this, 'order.other', []);
    expect(Odkey::refresh($approval->fresh())->status)->toBe('pending');
    $this->relay->decide($approval->id, 'approved');
    expect(Odkey::refresh($approval->fresh())->status)->toBe('approved');
});

it('expires at once what only a phone removed before had answered', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    failOn('update "odkey_approvals"');
    expect(fn () => Odkey::refresh($approval))->toThrow('The database went away.');
    $this->a->update(['revoked_at' => now()]);

    $this->relay->insteadOf['iphone-b'] = [['error' => 'recipient_not_linked'], 422];
    rescue(fn () => Odkey::authorize($this->user, 'order.other', [], 'Do it'), report: false);
    expect($approval->fresh()->status)->toBe('expired');
});

it('removes a phone whole or not at all', function () {
    $approval = ask($this, 'billing.admin', [], 'window', 3600);
    answerOn('iphone-b', 'approved');
    Odkey::refresh($approval);
    $this->relay->insteadOf['iphone-b'] = [['error' => 'recipient_not_linked'], 422];
    failOn('update "odkey_approvals"');

    expect(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'))->toThrow('The database went away.');
    expect($this->b->fresh()->isActive())->toBeTrue()->and($approval->fresh()->status)->toBe('approved');
});

// The other phones stop asking

it('takes the request off the other phones once the outcome is saved', function (string $decision) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $other = $this->relay->requestOn('iphone-b');
    answerOn('iphone-a', $decision);
    $saved = null;
    $this->relay->calls = [];
    $this->relay->meanwhile = function (string $call) use ($approval, &$saved) {
        if (str_starts_with($call, 'DELETE')) {
            $saved = [$approval->fresh()->status, cache()->lock('odkey:refresh:'.$approval->id, 1)->get()];
        }
    };
    Odkey::refresh($approval);

    expect($saved)->toBe([$decision, true])->and($this->relay->requests)->toBe([])
        ->and(array_values(preg_grep('/^DELETE/', $this->relay->calls)))->toBe(["DELETE /v1/requests/$other"]);
})->with(['approved', 'denied']);

it('takes nothing back while it waits, when it expires, or when another check settled it', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    Odkey::refresh($approval);
    $stale = ask($this, 'order.refund', ['id' => 2]);
    $this->relay->decide($stale->id, 'approved');
    $this->relay->meanwhile = fn (string $call) => OdkeyApproval::whereKey($stale->id)->update(['status' => 'expired']);
    Odkey::refresh($stale);
    $this->relay->meanwhile = null;
    $this->travelTo($approval->expires_at->addSeconds(31));
    expect(Odkey::refresh($approval)->status)->toBe('expired')->and($stale->status)->toBe('expired')
        ->and(preg_grep('/^DELETE/', $this->relay->calls))->toBe([]);
});

it('keeps the outcome when a request can\'t be taken back, and says nothing of it', function (Closure $given) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    answerOn('iphone-a', 'approved');
    $this->relay->meanwhile = function (string $call) use ($given) {
        if (str_starts_with($call, 'DELETE')) {
            $given->call($this);
        }
    };
    Exceptions::fake();

    $this->actingAs($this->user)->getJson('/odkey/approvals/'.$approval->id)->assertOk()->assertJson(['status' => 'approved']);
    Exceptions::assertNothingReported();
    expect(preg_grep('/^DELETE/', $this->relay->calls))->toHaveCount(1);
    $this->relay->meanwhile = null;
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status)->toBe('consumed');
})->with([
    'a relay without the call' => [fn () => $this->relay->withdraws = false],
    'answered meanwhile' => [fn () => answerOn('iphone-b', 'denied')],
    'refused' => [fn () => $this->relay->insteadOf['iphone-b'] = [['error' => 'too_many_requests'], 429]],
    'a failure' => [fn () => $this->relay->insteadOf['iphone-b'] = [['error' => 'down'], 503]],
    'no answer' => [fn () => $this->relay->insteadOf['iphone-b'] = 'nothing'],
    'something else breaks' => [fn () => throw new LogicException('The app\'s own fake refuses it.')],
]);
