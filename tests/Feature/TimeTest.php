<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/*
| A relay that takes the connection and never answers, for someone with three phones. It waits for real, so this
| file takes about 40 seconds.
*/

beforeEach(function () {
    // Nobody accepts: the system completes the connection, and no byte comes back.
    $this->server = stream_socket_server('tcp://127.0.0.1:0');
    config(['odkey.relay_url' => 'http://'.stream_socket_get_name($this->server, false)]);

    $this->relay = new FakeRelay;
    $this->hangs = null;
    // With nothing to return, the call goes out for real.
    Http::fake(fn (Request $request) => $this->hangs !== null && preg_match($this->hangs, $request->method()) === 1 ? null : $this->relay->handle($request));
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    linkPhone($this);
    linkAnother($this, 'iphone-b');
    linkAnother($this, 'iphone-c');
    $this->travelBack();
    Exceptions::fake();
});

afterEach(fn () => fclose($this->server));

/** Seconds something takes. */
function seconds(Closure $do): float
{
    $start = microtime(true);
    $do();

    return microtime(true) - $start;
}

it('gives up asking in 20 seconds', function () {
    $this->hangs = '/./';
    $took = seconds(fn () => expect(fn () => Odkey::authorize($this->user, 'order.refund', [], 'Do it'))->toThrow(RelayError::class, 'did not answer'));

    expect($took)->toBeGreaterThan(18.5)->toBeLessThan(20);
});

it('gives up a check in 15 seconds', function () {
    $approval = ask($this, 'order.refund', []);
    $this->hangs = '/./';
    $took = seconds(fn () => expect(Odkey::refresh($approval)->status)->toBe('pending'));

    expect($took)->toBeGreaterThan(14)->toBeLessThan(15)->and($approval->requests()->whereNull('ended_at')->count())->toBe(3);
});

it('gives up taking the requests back in 5 seconds', function () {
    $approval = ask($this, 'order.refund', []);
    $this->relay->decide($approval->id, 'approved');
    $this->hangs = '/DELETE/';
    $took = seconds(fn () => expect(Odkey::refresh($approval)->status)->toBe('approved'));

    expect($took)->toBeGreaterThan(4)->toBeLessThan(5);
    Exceptions::assertNothingReported();
});
