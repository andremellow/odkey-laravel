<?php

use Illuminate\Support\Facades\Exceptions;
use Odkey\Laravel\Exceptions\AccessBlocked;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Tests\Support\FakePhone;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* The keys of a phone besides the deciding one: where they come from, and when one takes another's place. */

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    $this->subject = app(\Odkey\Laravel\Odkey::class)->subject($this->user);
    $this->phone = $this->relay->phone();
});

/** The public half of a new key, as the relay would send it. */
function newPublicKey(): string
{
    return FakeRelay::spki(FakePhone::newKey());
}

// The checking key

it('keeps the checking key the phone made, when it is linked and before a request', function () {
    $this->phone->makeCallKey(1_800_000_000);
    $device = linkPhone($this);
    expect($device)->call_public_key->toBe(FakeRelay::spki($this->phone->callKey))->call_key_issued_at->toBe(1_800_000_000);

    $this->phone->makeCallKey(1_800_000_001);
    ask($this, 'order.refund', ['id' => 1]);
    expect($device->fresh())->call_public_key->toBe(FakeRelay::spki($this->phone->callKey))->call_key_issued_at->toBe(1_800_000_001);
});

it('keeps no checking key without a proof of this phone, and goes on', function (Closure $says, bool $linked) {
    Exceptions::fake();
    $this->phone->makeCallKey(1_800_000_000);
    $device = $linked ? linkPhone($this) : null;
    $kept = $device?->only(['call_public_key', 'call_key_issued_at']) ?? ['call_public_key' => null, 'call_key_issued_at' => null];

    $this->phone->makeCallKey(1_800_000_500);
    $this->phone->relaySays = $says->call($this, $this->phone);
    $device ??= linkPhone($this);
    expect($device->fresh()->only(['call_public_key', 'call_key_issued_at']))->toBe($kept);
    ask($this, 'order.refund', ['id' => 1]);
    expect($device->fresh()->only(['call_public_key', 'call_key_issued_at']))->toBe($kept);
    Exceptions::assertNothingReported();
})->with([
    'signed by another phone' => [function (FakePhone $phone) {
        $other = new FakePhone($phone->id);

        return ['call_key_signature' => FakePhone::sign(implode("\n", ['odkey-call-key-v1', $phone->id, FakeRelay::spki($phone->callKey), '1800000500']), $other->identityKey)];
    }],
    'for the id of another phone' => [fn (FakePhone $phone) => [
        'call_key_signature' => FakePhone::sign(implode("\n", ['odkey-call-key-v1', 'iphone-other', FakeRelay::spki($phone->callKey), '1800000500']), $phone->identityKey)]],
    'another key' => [fn () => ['call_public_key' => newPublicKey()]],
    'another time' => [fn () => ['call_key_issued_at' => 1_900_000_000]],
    'no key' => [fn () => ['call_public_key' => null]],
    'no time' => [fn () => ['call_key_issued_at' => null]],
    'no signature' => [fn () => ['call_key_signature' => null]],
    'a key that is a list' => [fn () => ['call_public_key' => ['x']]],
    'a time that is text' => [fn () => ['call_key_issued_at' => '1800000500']],
    'a signature that is a list' => [fn () => ['call_key_signature' => ['x']]],
    'a time of zero, signed' => [function (FakePhone $phone) {
        $phone->callKeyIssuedAt = 0;

        return [];
    }],
    'a key that is not P-256, signed' => [fn (FakePhone $phone) => ['call_public_key' => 'bm90IGEga2V5',
        'call_key_signature' => FakePhone::sign("odkey-call-key-v1\n{$phone->id}\nbm90IGEga2V5\n1800000500", $phone->identityKey)]],
])->with(['when linking' => false, 'when asking' => true]);

it('never lets a checking key of the same time or before take the place of the one kept', function (int $issuedAt) {
    $this->phone->makeCallKey(1_800_000_000);
    $device = linkPhone($this);
    $kept = $device->call_public_key;

    $this->phone->makeCallKey($issuedAt);
    ask($this, 'order.refund', ['id' => 1]);
    expect($device->fresh())->call_public_key->toBe($kept)->call_key_issued_at->toBe(1_800_000_000);
})->with(['the same' => 1_800_000_000, 'before' => 1_799_999_999]);

it('keeps the newer checking key when an older one arrives last', function () {
    $this->phone->makeCallKey(1_800_000_000);
    $device = linkPhone($this);
    $newest = newPublicKey();
    $this->phone->makeCallKey(1_800_000_100);
    // Another request of the app stores a newer one while this one waits for the relay.
    $this->relay->meanwhile = fn (string $call) => str_contains($call, 'service-links')
        ? OdkeyDevice::query()->update(['call_public_key' => $newest, 'call_key_issued_at' => 1_800_000_200]) : null;

    ask($this, 'order.refund', ['id' => 1]);
    expect($device->fresh())->call_public_key->toBe($newest)->call_key_issued_at->toBe(1_800_000_200);
});

it('goes on with a relay that gives no checking keys, and keeps the one it has', function () {
    $never = linkPhone($this);
    expect($never->fresh()->call_public_key)->toBeNull();
    $this->phone->makeCallKey(1_800_000_000);
    ask($this, 'order.refund', ['id' => 1]);
    $kept = $never->fresh()->call_public_key;

    $this->phone->callKey = null;
    $approval = ask($this, 'order.refund', ['id' => 2]);
    $this->relay->decide($approval->id, 'denied');
    expect($kept)->not->toBeNull()->and($never->fresh()->call_public_key)->toBe($kept)
        ->and(Odkey::refresh($approval)->status)->toBe('denied');
});

// The key that opens requests

it('seals for the phone\'s new key after it repaired it, with nothing to link again', function () {
    $device = linkPhone($this);
    ask($this, 'order.refund', ['id' => 1]);
    $this->phone->boxKey = FakePhone::newKey();
    ask($this, 'order.refund', ['id' => 2]);

    expect($this->relay->open($this->relay->latestRequest())['action'])->toBe('order.refund')
        ->and($device->fresh()->box_public_key)->toBe(FakeRelay::spki($this->phone->boxKey));
});

it('seals for the key it has when the relay gives one the phone did not sign, or none', function (array $says, bool $reported) {
    $device = linkPhone($this);
    $box = $device->fresh()->box_public_key;
    Exceptions::fake();
    $this->phone->relaySays = $says;

    ask($this, 'order.refund', ['id' => 1]);
    expect($this->relay->open($this->relay->latestRequest())['action'])->toBe('order.refund')
        ->and($device->fresh()->box_public_key)->toBe($box);
    $reported ? Exceptions::assertReported(RelayError::class) : Exceptions::assertNothingReported();
})->with([
    'another key' => [fn () => ['box_public_key' => newPublicKey()], true],
    'not a key' => [['box_public_key' => 'nothing'], true],
    'a list' => [['box_public_key' => ['x']], true],
    'no signature' => [['box_signature' => null], true],
    'none' => [['box_public_key' => null, 'box_signature' => null], false],
]);

it('sends nothing to a phone whose only key it did not sign, and asks the others', function () {
    linkPhone($this);
    $this->relay->phone('iphone-b')->relaySays = ['box_public_key' => newPublicKey()];
    Exceptions::fake();
    $swapped = linkAnother($this, 'iphone-b');
    Exceptions::assertReported(RelayError::class);
    expect($swapped->box_public_key)->toBeNull();

    ask($this, 'order.refund', ['id' => 1]);
    expect(array_column($this->relay->requests, 'to'))->toBe(['iphone-test']);
});

it('takes the new keys of every phone, also after one whose key it did not sign', function () {
    $repaired = linkPhone($this);
    $this->relay->phone('iphone-b')->opensSealed = false;
    $updated = linkAnother($this, 'iphone-b');
    expect($updated->box_public_key)->toBeNull();
    // Linked last, so it is the first one looked at.
    linkAnother($this, 'iphone-c');
    $this->relay->phone('iphone-c')->relaySays = ['box_public_key' => newPublicKey()];

    $this->phone->boxKey = FakePhone::newKey();
    $this->phone->makeCallKey(1_800_000_000);
    $this->relay->phone('iphone-b')->opensSealed = true;
    Exceptions::fake();
    ask($this, 'order.refund', ['id' => 1]);

    expect(array_column($this->relay->requests, 'to'))->toEqualCanonicalizing(['iphone-test', 'iphone-b', 'iphone-c'])
        ->and($repaired->fresh()->call_public_key)->toBe(FakeRelay::spki($this->phone->callKey));
    foreach ($this->relay->requests as $request) {
        expect($this->relay->open($request)['action'])->toBe('order.refund');
    }
    Exceptions::assertReportedCount(1);
});

it('reports each phone whose key it did not sign', function () {
    linkPhone($this);
    linkAnother($this, 'iphone-b');
    foreach (['iphone-test', 'iphone-b'] as $phone) {
        $this->relay->phone($phone)->relaySays = ['box_public_key' => newPublicKey()];
    }
    Exceptions::fake();
    ask($this, 'order.refund', ['id' => 1]);

    Exceptions::assertReportedCount(2);
});

it('asks with the keys it has when the lookup fails, and only the phones it has one for', function (string|array $instead) {
    linkPhone($this);
    $this->relay->phone('iphone-b')->opensSealed = false;
    linkAnother($this, 'iphone-b');
    Exceptions::fake();
    $this->relay->insteadOf['links'] = $instead;

    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect(array_column($this->relay->requests, 'to'))->toBe(['iphone-test'])
        ->and($approval->device->iphone_id)->toBe('iphone-test')
        ->and(OdkeyDevice::active()->count())->toBe(2);
    Exceptions::assertReported(RelayError::class);

    // With no key at all there is nobody to ask.
    OdkeyDevice::query()->update(['box_public_key' => null]);
    $this->relay->requests = [];
    expect(fn () => Odkey::authorize($this->user, 'order.cancel', [], 'Do it'))->toThrow(RelayError::class);
    expect($this->relay->requests)->toBeEmpty()->and(OdkeyDevice::active()->count())->toBe(2)
        ->and($this->user->odkeyApprovals()->where('action', 'order.cancel')->count())->toBe(0);
})->with([
    'no answer' => 'nothing',
    'a page' => 'page',
    'a failure' => [[['error' => 'down'], 503]],
    'refused' => [[['error' => 'too_many_requests'], 429]],
    'a list without the word links' => [[[], 200]],
    'an object in place of the list' => [['{"links":{}}', 200]],
    'text in place of the list' => [[['links' => 'none'], 200]],
    'a list with something else in it' => [[['links' => ['x']], 200]],
    'a phone with no id' => [[['links' => [['iphone_id' => 'iphone-test']]], 200]],
    'a phone whose id is a number' => [[['links' => [['id' => 1]]], 200]],
    'the list with another status' => [[['links' => []], 202]],
]);

it('says that access is blocked when the relay refuses the lookup and there is nobody to ask', function () {
    linkPhone($this);
    OdkeyDevice::query()->update(['box_public_key' => null]);
    $this->relay->insteadOf['links'] = [['error' => 'person_not_allowed'], 403];

    expect(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'))->toThrow(AccessBlocked::class);
    expect(OdkeyDevice::active()->count())->toBe(1);
});

it('forgets a phone that is not in the relay\'s list, with its approvals', function () {
    $gone = linkPhone($this);
    $window = ask($this, 'billing.admin', [], 'window', 3600);
    $this->relay->decide($window->id, 'approved');
    Odkey::refresh($window);
    linkAnother($this, 'iphone-b');
    $this->relay->unlinkOnPhone($gone->link_id);

    ask($this, 'order.refund', ['id' => 1]);
    expect($gone->fresh()->isActive())->toBeFalse()->and($window->fresh()->status)->toBe('expired')
        ->and(array_column($this->relay->requests, 'to'))->toBe(['iphone-b'])
        ->and($this->relay->calls)->toHaveCount(2);
});

it('forgets every phone when the relay\'s list is empty', function () {
    $device = linkPhone($this);
    $this->relay->insteadOf['links'] = [['links' => []], 200];

    expect(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'))->toThrow(NoDeviceLinked::class);
    expect($device->fresh()->isActive())->toBeFalse();
});

it('looks the keys up only when it asks', function () {
    linkPhone($this);
    linkAnother($this, 'iphone-b');

    $approval = ask($this, 'order.refund', ['id' => 1]);
    expect($this->relay->calls)->toBe(['GET /v1/service-links?subject='.$this->subject, 'POST /v1/requests', 'POST /v1/requests']);

    $ids = array_keys($this->relay->requests);
    $this->relay->calls = [];
    Odkey::refresh($approval);
    expect($this->relay->calls)->toEqualCanonicalizing(array_map(fn ($id) => "GET /v1/requests/$id/response?wait=0", $ids));

    $this->relay->decide($approval->id, 'approved');
    $other = array_values(array_diff($ids, [$approval->id]))[0];
    $this->relay->calls = [];
    Odkey::refresh($approval);
    expect($this->relay->calls)->toHaveCount(3)->and($this->relay->calls[2])->toBe("DELETE /v1/requests/$other");

    $this->relay->calls = [];
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status)->toBe('consumed')
        ->and($this->relay->calls)->toBe([]);
});

// The same phone linked again

it('keeps the keys of a phone linked again when the relay gives none, unless it is another identity', function (bool $sameIdentity) {
    $this->phone->makeCallKey(1_800_000_000);
    $first = linkPhone($this);
    allowLink($this);
    $this->phone->relaySays = ['box_public_key' => null, 'call_public_key' => null];
    if (! $sameIdentity) {
        $this->phone->identityKey = FakePhone::newKey();
    }

    $again = linkPhone($this)->fresh();
    $kept = $sameIdentity ? $first->fresh()->only(['box_public_key', 'call_public_key', 'call_key_issued_at']) : ['box_public_key' => null, 'call_public_key' => null, 'call_key_issued_at' => null];
    expect($again->id)->toBe($first->id)->and(OdkeyDevice::count())->toBe(1)
        ->and($again->only(['box_public_key', 'call_public_key', 'call_key_issued_at']))->toBe($kept)
        ->and($again->public_key)->toBe($this->phone->publicKey())
        ->and($sameIdentity)->toBe($again->box_public_key !== null);
})->with(['the same' => true, 'another' => false]);

it('takes the keys of a new identity, however old its checking key is', function () {
    $this->phone->makeCallKey(1_800_000_000);
    linkPhone($this);
    allowLink($this);
    $this->phone->identityKey = FakePhone::newKey();
    $this->phone->makeCallKey(1_700_000_000);

    expect(linkPhone($this)->fresh())->call_public_key->toBe(FakeRelay::spki($this->phone->callKey))->call_key_issued_at->toBe(1_700_000_000);
});

it('links a phone whole or not at all', function () {
    $this->relay->phone()->makeCallKey(1_800_000_000);
    failOn('"call_public_key" =');

    expect(fn () => linkPhone($this))->toThrow('The database went away.');
    expect(OdkeyDevice::count())->toBe(0);
});
