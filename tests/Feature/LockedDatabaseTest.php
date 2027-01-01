<?php

use Illuminate\Support\Facades\DB;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* The suite runs each test inside a transaction, where nothing is tried again: this one has a database of its own. */

beforeEach(function () {
    config(['database.connections.own' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true], 'database.default' => 'own']);
    $this->artisan('migrate', ['--database' => 'own'])->assertSuccessful();
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    linkPhone($this);
});

it('keeps an answer, which the relay gives only once, when the database is locked at that moment', function (string $decision, string $message) {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, $decision);
    expect(DB::transactionLevel())->toBe(0);
    failOn('update "odkey_approvals"', $message);

    expect(Odkey::refresh($approval)->status)->toBe($decision)->and(DB::transactionLevel())->toBe(0);
})->with(['approved', 'denied'])->with(['database is locked', 'deadlock detected']);

it('does not hide any other failure of the database, and leaves nothing open', function () {
    $approval = ask($this, 'order.refund', ['id' => 1]);
    $this->relay->decide($approval->id, 'approved');
    failOn('update "odkey_approvals"');

    expect(fn () => Odkey::refresh($approval))->toThrow(RuntimeException::class, 'The database went away.')
        ->and($approval->fresh()->status)->toBe('pending')->and(DB::transactionLevel())->toBe(0);
});
