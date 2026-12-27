<?php

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Support\Wire;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
});

function linkPhone(object $test): OdkeyDevice
{
    $session = Odkey::startLink($test->user);
    $test->relay->scan($session->url);

    return Odkey::completeLink($test->user, $session->code);
}

/** Runs authorize and returns the pending approval it asked for. */
function ask(object $test, string $action, mixed $payload, ?string $policy = null, ?int $ttl = null): OdkeyApproval
{
    try {
        Odkey::authorize($test->user, $action, $payload, 'Do it', $policy, $ttl);
    } catch (ApprovalRequired $e) {
        return $e->approval;
    }
    throw new RuntimeException('expected ApprovalRequired');
}

it('registers the app with its public key', function () {
    expect($this->relay->services['svc-test'])->name->toBe('Test App')
        ->key->toBe(app(\Odkey\Laravel\Odkey::class)->key()->publicKey());
});

it('links an iPhone through the QR and checks the key with the QR secret', function () {
    $session = Odkey::startLink($this->user);
    expect(Odkey::completeLink($this->user, $session->code))->toBeNull();

    $this->relay->scan($session->url);
    expect($this->relay->lastQr)->account->toBe('ana@example.invalid')->subject->toBe(app(\Odkey\Laravel\Odkey::class)->subject($this->user));

    // Someone else can't complete this person's link.
    $other = User::create(['name' => 'Eve', 'email' => 'eve@example.invalid', 'password' => 'x']);
    expect(Odkey::completeLink($other, $session->code))->toBeNull();

    $device = Odkey::completeLink($this->user, $session->code);
    expect($device)->public_key->toBe($this->relay->iphonePublicKey)->name->toBe('Test iPhone')
        ->and($device->short_code)->toMatch('/^\d{3} \d{3}$/')
        ->and($this->user->odkeyDevices()->count())->toBe(1);
});

it('refuses a link whose key the relay swapped', function () {
    $session = Odkey::startLink($this->user);
    $other = openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]);
    $this->relay->scan($session->url, preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($other)['key']));

    expect(fn () => Odkey::completeLink($this->user, $session->code))->toThrow(RelayError::class);
    expect(Odkey::hasDevice($this->user))->toBeFalse();
});

it('seals what it asks, so only the iPhone reads it', function () {
    linkPhone($this);
    ask($this, 'order.refund', ['id' => 1]);

    $envelope = $this->relay->latestRequest();
    expect(array_keys($envelope['body']))->toEqualCanonicalizing(['subject', 'policy', 'ttl_requested', 'action_format', 'sealed_details'])
        ->and(json_encode($envelope))->not->toContain('ana@example.invalid')->not->toContain('order.refund')->not->toContain('Do it');

    expect($this->relay->open($envelope))->action->toBe('order.refund')->summary->toBe('Do it')->account->toBe('ana@example.invalid')
        ->payload_hash->toBe(Wire::payloadHash(['id' => 1]))->size->toBe(1024);
});

it('asks an older iPhone app in the clear, without the account, until it opens sealed requests', function () {
    $this->relay->opensSealed = false;
    linkPhone($this);
    ask($this, 'order.refund', ['id' => 1]);

    expect($this->relay->latestRequest()['body'])->action->toBe('order.refund')->not->toHaveKey('account')->not->toHaveKey('sealed_details')
        ->and(json_encode($this->relay->latestRequest()))->not->toContain('ana@example.invalid');

    // The person updated odkey: no new link needed.
    $this->relay->opensSealed = true;
    ask($this, 'order.refund', ['id' => 2]);
    expect($this->relay->open($this->relay->latestRequest()))->payload_hash->toBe(Wire::payloadHash(['id' => 2]));

    // From then on the relay can't bring it back to the clear by hiding the key.
    $this->relay->opensSealed = false;
    ask($this, 'order.refund', ['id' => 3]);
    expect($this->relay->latestRequest()['body'])->toHaveKey('sealed_details');
});

it('refuses an answer the person gave to another app', function (array $given) {
    linkPhone($this);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved', ...$given);

    expect(Odkey::refresh($approval)->status)->toBe('expired')
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
})->with([
    'naming that app' => [['answeredTo' => 'svc-other']],
    'in the older text, which names no app' => [['oldAnswer' => true]],
]);

it('accepts the older answer from an older iPhone app', function () {
    $this->relay->opensSealed = false;
    linkPhone($this);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved');

    expect(Odkey::refresh($approval)->status)->toBe('approved');
});

it('signs and checks the same answer text as the iPhone', function () {
    expect(Wire::actionAnswer('01J', 'svc-x', 'd', 'approved', 60))->toBe("odkey-action-answer-v1\n01J\nsvc-x\nd\napproved\n60")
        ->and(Wire::actionAnswer('01J', 'svc-x', 'd', 'denied', null))->toBe("odkey-action-answer-v1\n01J\nsvc-x\nd\ndenied\n");
});

it('sends nothing in the clear when encryption is required', function () {
    config(['odkey.require_encryption' => true]);
    app()->forgetInstance(\Odkey\Laravel\Odkey::class);
    Odkey::clearResolvedInstances();
    $this->relay->opensSealed = false;
    linkPhone($this);

    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow(RelayError::class);
    expect($this->relay->requests)->toBeEmpty();
});

it('refuses a box key the relay swapped', function () {
    $this->relay->opensSealed = false;
    linkPhone($this);
    $this->relay->opensSealed = true;
    $this->relay->swappedBox = FakeRelay::spki(openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]));

    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow(RelayError::class);
    expect($this->relay->requests)->toBeEmpty();
});

it('asks the iPhone once, then spends the approval exactly once', function () {
    linkPhone($this);
    $data = ['template' => 7, 'body' => 'Olá'];

    $approval = ask($this, 'feedback.template.publish', $data);
    $envelope = $this->relay->latestRequest();
    expect($envelope['body']['policy'])->toBe('once')
        ->and($this->relay->open($envelope))->action->toBe('feedback.template.publish')
        ->payload_hash->toBe(Wire::payloadHash(['body' => 'Olá', 'template' => 7]));

    // Still waiting: the same request, not a new one.
    expect(ask($this, 'feedback.template.publish', $data)->id)->toBe($approval->id)
        ->and($this->relay->requests)->toHaveCount(1);

    $this->relay->decide($approval->id, 'approved', 120);

    $granted = Odkey::authorize($this->user, 'feedback.template.publish', $data, 'Do it');
    expect($granted->id)->toBe($approval->id)->and($granted->status)->toBe('consumed');

    // Spent: doing it again asks again.
    expect(ask($this, 'feedback.template.publish', $data)->id)->not->toBe($approval->id);
});

it('does not use an approval for other data', function () {
    linkPhone($this);
    $approval = ask($this, 'feedback.template.publish', ['template' => 7]);
    $this->relay->decide($approval->id, 'approved');
    Odkey::refresh($approval);

    expect(Odkey::granted($this->user, 'feedback.template.publish', ['template' => 8]))->toBeFalse()
        ->and(Odkey::granted($this->user, 'feedback.template.publish', ['template' => 7]))->toBeTrue()
        ->and(Odkey::granted($this->user, 'feedback.template.publish', ['template' => 7]))->toBeFalse();
});

it('keeps a window approval for the action, whatever the data, until it ends', function () {
    linkPhone($this);
    $approval = ask($this, 'feedback.admin', ['a' => 1], 'window', 300);
    $this->relay->decide($approval->id, 'approved', 60);

    expect(Odkey::authorize($this->user, 'feedback.admin', ['a' => 1], 'x', 'window')->id)->toBe($approval->id)
        ->and(Odkey::authorize($this->user, 'feedback.admin', ['b' => 2], 'x', 'window')->id)->toBe($approval->id);

    $this->travel(61)->seconds();
    expect(fn () => Odkey::authorize($this->user, 'feedback.admin', ['a' => 1], 'x', 'window'))->toThrow(ApprovalRequired::class);
});

it('reports a denial and ignores answers the iPhone did not sign', function () {
    linkPhone($this);
    $approval = ask($this, 'projects.delete', ['id' => 1]);
    $this->relay->decide($approval->id, 'denied');
    expect(fn () => Odkey::authorize($this->user, 'projects.delete', ['id' => 1], 'x'))->toThrow(ApprovalDenied::class);

    $this->travel(31)->seconds();
    $forged = ask($this, 'projects.delete', ['id' => 1]);
    $this->relay->decide($forged->id, 'approved', null, base64_encode(random_bytes(70)));
    Odkey::refresh($forged);
    expect($forged->fresh()->status)->toBe('expired')
        ->and(Odkey::granted($this->user, 'projects.delete', ['id' => 1]))->toBeFalse();
});

it('refuses an answer longer than asked', function () {
    linkPhone($this);
    $approval = ask($this, 'projects.delete', ['id' => 1], 'once', 60);
    $this->relay->decide($approval->id, 'approved', 61);

    expect(Odkey::refresh($approval)->status)->toBe('expired');
});

it('needs a linked iPhone, and forgets one removed on the iPhone', function () {
    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(NoDeviceLinked::class);

    $device = linkPhone($this);
    $this->relay->unlinkOnPhone($device->link_id);

    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(NoDeviceLinked::class)
        ->and($device->fresh()->revoked_at)->not->toBeNull();
});

it('ends what an iPhone approved when it is removed, and keeps what another one approved', function () {
    $removed = linkPhone($this);
    $window = ask($this, 'billing.admin', [], 'window', 3600);
    $this->relay->decide($window->id, 'approved');
    $once = ask($this, 'projects.delete', ['id' => 1]);
    $this->relay->decide($once->id, 'approved');
    Odkey::refresh($window);
    Odkey::refresh($once);
    $waiting = ask($this, 'order.refund', ['id' => 1]);

    expect(fn () => Odkey::startLink($this->user))->toThrow(ApprovalRequired::class);
    $this->relay->decide($this->relay->latestRequest()['id'], 'approved');
    $this->relay->iphoneId = 'iphone-second';
    $this->travel(1)->seconds();
    linkPhone($this);
    $kept = ask($this, 'reports.admin', [], 'window', 3600);
    $this->relay->decide($kept->id, 'approved');
    Odkey::refresh($kept);

    expect(fn () => Odkey::unlink($this->user, $removed))->toThrow(ApprovalRequired::class);
    $this->relay->decide($this->relay->latestRequest()['id'], 'approved');
    expect(Odkey::granted($this->user, 'billing.admin', [], 'window'))->toBeTrue();
    Odkey::unlink($this->user, $removed);

    // An answer that was already on its way counts for nothing.
    $this->relay->decide($waiting->id, 'approved');
    expect(Odkey::granted($this->user, 'billing.admin', [], 'window'))->toBeFalse()
        ->and(Odkey::granted($this->user, 'projects.delete', ['id' => 1]))->toBeFalse()
        ->and(Odkey::refresh($waiting->fresh())->status)->toBe('expired')
        ->and($window->fresh()->isUsable())->toBeFalse()
        ->and(Odkey::granted($this->user, 'reports.admin', [], 'window'))->toBeTrue();
});

it('does not use an approval from an iPhone removed before the update', function () {
    $device = linkPhone($this);
    $approval = ask($this, 'billing.admin', [], 'window', 3600);
    $this->relay->decide($approval->id, 'approved');
    Odkey::refresh($approval);
    $device->update(['revoked_at' => now()]);

    expect(Odkey::granted($this->user, 'billing.admin', [], 'window'))->toBeFalse();
});

it('ends the approvals of an iPhone it finds was removed on the iPhone', function () {
    $device = linkPhone($this);
    $approval = ask($this, 'billing.admin', [], 'window', 3600);
    $this->relay->decide($approval->id, 'approved');
    Odkey::refresh($approval);
    $this->relay->unlinkOnPhone($device->link_id);

    expect(fn () => Odkey::authorize($this->user, 'x.y', [], 'x'))->toThrow(NoDeviceLinked::class)
        ->and($approval->fresh()->status)->toBe('expired');
});

it('asks the linked iPhone before linking another one, and before removing one', function () {
    $device = linkPhone($this);

    try {
        Odkey::startLink($this->user);
        $this->fail('expected an approval');
    } catch (ApprovalRequired $e) {
        expect($e->approval->action)->toBe('odkey.device.link');
        $this->relay->decide($e->approval->id, 'approved');
    }
    expect(Odkey::startLink($this->user)->url)->toStartWith('odkey://service?d=');

    try {
        Odkey::unlink($this->user, $device);
        $this->fail('expected an approval');
    } catch (ApprovalRequired $e) {
        expect($e->approval->action)->toBe('odkey.device.unlink');
        $this->relay->decide($e->approval->id, 'approved');
    }
    Odkey::unlink($this->user, $device);
    expect(Odkey::hasDevice($this->user))->toBeFalse()
        ->and($this->relay->links[$device->link_id]['revoked'])->toBeTrue();
});

it('protects a route with the middleware: 428 until approved, then runs once', function () {
    linkPhone($this);
    Route::post('/projects/{id}/delete', fn () => 'deleted')
        ->middleware(['web', 'odkey.approve:projects.delete']);
    $this->withoutMiddleware(VerifyCsrfToken::class);
    $this->actingAs($this->user);

    $first = $this->postJson('/projects/5/delete')->assertStatus(428)->json('approval');
    $this->getJson('/odkey/approvals/'.$first['id'])->assertOk()->assertJson(['status' => 'pending']);

    $this->relay->decide($first['id'], 'approved');
    $this->getJson('/odkey/approvals/'.$first['id'])->assertJson(['status' => 'approved']);

    $this->postJson('/projects/5/delete')->assertOk()->assertSee('deleted');
    $this->postJson('/projects/5/delete')->assertStatus(428);
    // Another project is another approval.
    expect($this->postJson('/projects/6/delete')->assertStatus(428)->json('approval.id'))->not->toBe($first['id']);
});

it('shows another person nothing of an approval', function () {
    linkPhone($this);
    $approval = ask($this, 'x.y', []);
    $other = User::create(['name' => 'Eve', 'email' => 'eve@example.invalid', 'password' => 'x']);

    $this->actingAs($other)->getJson('/odkey/approvals/'.$approval->id)->assertNotFound();
});

it('keeps an answer when two tabs refresh the same approval', function () {
    linkPhone($this);
    $approval = ask($this, 'feedback.template.publish', ['a' => 1]);
    $otherTab = OdkeyApproval::find($approval->id);
    $this->relay->decide($approval->id, 'approved', 120);

    // While one refresh holds the answer, another one leaves the approval alone.
    $lock = cache()->lock('odkey:refresh:'.$approval->id, 15);
    $lock->get();
    expect(Odkey::refresh($otherTab)->status)->toBe('pending');
    $lock->release();

    expect(Odkey::refresh($approval)->status)->toBe('approved');

    // The relay now answers 404; the stale copy reloads instead of marking it expired.
    expect(Odkey::refresh($otherTab)->status)->toBe('approved')
        ->and(OdkeyApproval::find($approval->id)->status)->toBe('approved');
});

it('keeps an approval pending and reports it when the relay fails', function () {
    linkPhone($this);
    $approval = ask($this, 'feedback.template.publish', ['a' => 1]);
    Exceptions::fake();
    $this->relay->down = true;

    expect(Odkey::refresh($approval)->status)->toBe('pending')
        ->and(OdkeyApproval::find($approval->id)->status)->toBe('pending');
    Exceptions::assertReported(RelayError::class);
});

it('stays pending while the relay is off, or something else answers for it', function (string $instead) {
    linkPhone($this);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved', 120);
    Exceptions::fake();
    $this->relay->instead = $instead;

    expect(Odkey::refresh($approval)->status)->toBe('pending')
        ->and(ask($this, 'order.refund', ['id' => 1])->id)->toBe($approval->id);
    Exceptions::assertReported(RelayError::class);

    // Back: the answer was waiting there.
    $this->relay->instead = null;
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($approval->id);
})->with(['nothing', 'page']);

it('says the relay did not answer, with its own exception', function () {
    linkPhone($this);
    $this->relay->instead = 'nothing';
    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))->toThrow(RelayError::class, 'did not answer');
});

it('keeps the link code when something else answers for the relay', function (string $instead) {
    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url);
    $this->relay->instead = $instead;
    expect(fn () => Odkey::completeLink($this->user, $session->code))->toThrow(RelayError::class);

    $this->relay->instead = null;
    expect(Odkey::completeLink($this->user, $session->code))->toBeInstanceOf(OdkeyDevice::class);
})->with(['nothing', 'page']);

it('asks the iPhone once when the same button is pressed twice at once', function () {
    linkPhone($this);
    $first = ask($this, 'order.refund', ['id' => 1]);
    $sent = count($this->relay->requests);
    // The first press is still asking: its approval isn't stored yet.
    $row = $first->getAttributes();
    $first->delete();
    $lock = cache()->lock(app(\Odkey\Laravel\Odkey::class)->askLockKey($this->user, 'order.refund', Wire::payloadHash(['id' => 1]), 'once'), 40);
    $lock->get();
    Sleep::fake();
    Sleep::whenFakingSleep(function () use ($row, $lock) {
        OdkeyApproval::query()->insertOrIgnore($row);
        $lock->release();
    });

    expect(ask($this, 'order.refund', ['id' => 1])->id)->toBe($first->id)
        ->and($this->relay->requests)->toHaveCount($sent);
});

it('takes the approval of any of the requests waiting for the same action', function () {
    linkPhone($this);
    $first = ask($this, 'order.refund', ['id' => 1]);
    OdkeyApproval::whereKey($first->id)->update(['status' => 'consumed']);
    $second = ask($this, 'order.refund', ['id' => 1]);
    OdkeyApproval::whereKey($first->id)->update(['status' => 'pending', 'created_at' => now()->subSeconds(5)]);
    $this->relay->decide($first->id, 'approved', 120);

    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($first->id)
        ->and(OdkeyApproval::find($second->id)->status)->toBe('pending');
});

it('shows the QR at the first try to whoever removed the account on their only iPhone', function () {
    $device = linkPhone($this);
    $this->relay->unlinkOnPhone($device->link_id);

    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url);
    expect(Odkey::completeLink($this->user, $session->code))->toBeInstanceOf(OdkeyDevice::class);
});

it('asks again when the request it would wait for has expired', function () {
    linkPhone($this);
    $old = ask($this, 'order.refund', ['id' => 1]);
    $this->travelTo($old->expires_at->addSecond());

    // The relay may still have an answer for a moment, but the iPhone no longer shows it.
    expect(ask($this, 'order.refund', ['id' => 1])->id)->not->toBe($old->id);
});
