<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Exceptions;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Support\Wire;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* An app that updated the package while approvals were on their way, for someone who has two phones. */

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    linkPhone($this);
    linkAnother($this, 'iphone-new');
});

/** An approval as the older package left it: asked of the newest phone alone, sealed or in the clear. */
function askedBefore(object $test, bool $sealed = true): OdkeyApproval
{
    $approval = ask($test, 'order.refund', ['id' => 1]);
    $approval->requests()->delete();
    $test->relay->requests = [$approval->id => $test->relay->requests[$approval->id]];
    if (! $sealed) {
        $body = ['subject' => Odkey::subject($test->user), 'action' => 'order.refund', 'summary' => 'Do it', 'payload_hash' => $approval->payload_hash, 'policy' => 'once', 'ttl_requested' => 300];
        $envelope = ['body' => $body] + $test->relay->requests[$approval->id];
        $test->relay->requests[$approval->id] = ['signature' => app(\Odkey\Laravel\Odkey::class)->key()->sign(Wire::request($envelope))] + $envelope;
        $approval->update(['sealed_hash' => null]);
    }

    return OdkeyApproval::find($approval->id);
}

it('takes the answer of an encrypted request that was waiting, and uses it once', function () {
    $approval = askedBefore($this);
    expect(Odkey::refresh($approval))->status->toBe('pending')->toPublicArray()->toMatchArray(['device' => 'Test iPhone']);
    $this->relay->decide($approval->id, 'approved');

    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($approval->id)
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
});

it('uses once an approval that was already given', function () {
    $approval = askedBefore($this);
    $approval->update(['status' => 'approved', 'decided_at' => now(), 'approved_until' => now()->addMinute()]);

    expect(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeTrue()
        ->and(Odkey::granted($this->user, 'order.refund', ['id' => 1]))->toBeFalse();
});

it('expires a request that waited in the clear when it is answered, and asks again', function (string $decision) {
    $approval = askedBefore($this, sealed: false);
    expect(Odkey::refresh($approval)->status)->toBe('pending');
    $this->relay->decide($approval->id, $decision);
    Exceptions::fake();

    $next = ask($this, 'order.refund', ['id' => 1]);
    expect($approval->fresh()->status)->toBe('expired')->and($next->id)->not->toBe($approval->id)
        ->and($this->relay->requests[$next->id]['body'])->toHaveKey('sealed_details');
    Exceptions::assertReported(RelayError::class);
})->with(['approved', 'denied']);

it('approves nothing before the migration ran', function () {
    $this->relay->phone()->makeCallKey(1_800_000_000);
    $waiting = askedBefore($this);
    $this->relay->decide($waiting->id, 'approved');
    (require PHONES_MIGRATION)->down();
    $before = OdkeyApproval::where('status', 'approved')->count();

    expect(fn () => Odkey::authorize($this->user, 'order.cancel', [], 'Do it'))->toThrow(QueryException::class)
        ->and(fn () => Odkey::refresh($waiting))->toThrow(QueryException::class)
        ->and(OdkeyApproval::where('action', 'order.cancel')->count())->toBe(0)
        ->and(OdkeyApproval::where('status', 'approved')->count())->toBe($before)
        ->and(OdkeyDevice::active()->count())->toBe(2);

    // Nothing of that stays in the way once it runs.
    (require PHONES_MIGRATION)->up();
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->id)->toBe($waiting->id);
});
