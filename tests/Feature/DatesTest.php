<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* Apps with dates that can't change, in timezones other than UTC, and dates of the relay that can't be trusted. */

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
});

afterEach(function () {
    Date::useDefault();
    date_default_timezone_set('UTC');
});

/** One phone, or two. */
function linkPhones(object $test, int $phones): void
{
    linkPhone($test);
    if ($phones === 2) {
        linkAnother($test, 'iphone-b');
    }
}

it('links and asks in an app with immutable dates', function (int $phones) {
    Date::use(CarbonImmutable::class);
    linkPhones($this, $phones);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved');

    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status)->toBe('consumed')
        ->and(Odkey::startLink(User::create(['name' => 'Bia', 'email' => 'bia@example.invalid', 'password' => 'x']))->expiresAt)->toBeInstanceOf(CarbonImmutable::class);
})->with([1, 2]);

it('keeps the time an approval waits in the timezone of the app', function (string $timezone, int $phones) {
    config(['app.timezone' => $timezone]);
    date_default_timezone_set($timezone);
    $this->freezeSecond();
    linkPhones($this, $phones);
    foreach (['iphone-test', 'iphone-b'] as $phone) {
        $this->relay->phone($phone)->decidesIn = 40;
    }
    $approval = ask($this, 'order.refund', ['id' => 1])->fresh();

    expect($approval->expires_at->getTimestamp())->toBe(now()->addSeconds(40)->getTimestamp())
        ->and($approval->requests->map(fn ($request) => $request->expires_at->getTimestamp())->unique()->all())
        ->toBe($phones === 2 ? [now()->addSeconds(40)->getTimestamp()] : []);
    expect(Odkey::refresh($approval)->isPending())->toBeTrue();
    $this->relay->decide($approval->id, 'approved');
    expect(Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it')->status)->toBe('consumed');
})->with(['Asia/Tokyo', 'America/Sao_Paulo'])->with([1, 2]);

it('never waits longer than it asked for', function () {
    $this->freezeSecond();
    linkPhones($this, 2);
    $this->relay->phone('iphone-b')->decidesIn = 86_400 * 365;
    $this->relay->phone('iphone-a')->decidesIn = 20;
    $approval = ask($this, 'order.refund', ['id' => 1])->fresh();

    expect($approval->expires_at->getTimestamp())->toBe(now()->addSeconds(60)->getTimestamp())
        ->and($approval->requests->max(fn ($request) => $request->expires_at->getTimestamp()))->toBe(now()->addSeconds(60)->getTimestamp());
});

it('waits as long as it asked for when the relay says no time', function (array $answer) {
    $this->freezeSecond();
    linkPhones($this, 1);
    $this->relay->insteadOf['iphone-test'] = [$answer, 201];
    $approval = ask($this, 'order.refund', ['id' => 1])->fresh();

    expect($approval->status)->toBe('pending')->and($approval->expires_at->getTimestamp())->toBe(now()->addSeconds(60)->getTimestamp());
})->with(['not there' => [['id' => 'x']], 'null' => [['id' => 'x', 'expires_at' => null]]]);

it('takes a time it can\'t read for something that isn\'t the relay', function (mixed $expires) {
    linkPhones($this, 1);
    $this->relay->insteadOf['iphone-test'] = [['expires_at' => $expires], 201];

    expect(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'))->toThrow(RelayError::class, 'Something that is not the odkey relay');
    expect(OdkeyApproval::count())->toBe(0);
})->with(['a list' => [['x']], 'words' => 'soon', 'a number' => 5, 'true' => true, 'no such day' => '2027-13-45T00:00:00Z', 'nothing in it' => '']);

it('waits for the other phone, and for that one in doubt, when it can\'t read the time of one', function () {
    linkPhones($this, 2);
    $this->relay->insteadOf['iphone-b'] = [['expires_at' => 'soon'], 201];
    $approval = ask($this, 'order.refund', ['id' => 1]);

    expect($approval->device->iphone_id)->toBe($this->relay->requests[$approval->id]['to'])->not->toBe('iphone-b')
        ->and($approval->requests()->count())->toBe(2);
});
