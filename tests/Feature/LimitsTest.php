<?php

use Illuminate\Support\Facades\Route;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

/* The limits of the package's own routes, as its page uses them: a check every 2 seconds while the person decides. */

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
    linkPhone($this);
    $this->actingAs($this->user);
    $this->freezeSecond(); // every call below is in the same minute
});

/** The page follows a QR until the phone in hand scans it. */
function scanFromThePage(object $test, string $phone, array $session): void
{
    for ($i = 0; $i < 15; $i++) {
        $test->getJson('/odkey/links/'.$session['code'])->assertOk()->assertJson(['linked' => false]);
    }
    $test->relay->iphoneId = $phone;
    $test->relay->scan($session['url']);
    $test->getJson('/odkey/links/'.$session['code'])->assertOk()->assertJson(['linked' => true]);
}

it('links two more phones in the same minute, however many times the page checks', function () {
    $approval = $this->postJson('/odkey/links')->assertStatus(428)->json('approval');
    for ($i = 0; $i < 25; $i++) {
        $this->getJson('/odkey/approvals/'.$approval['id'])->assertOk()->assertJson(['status' => 'pending']);
    }
    $this->relay->decide($approval['id'], 'approved');
    $this->getJson('/odkey/approvals/'.$approval['id'])->assertOk()->assertJson(['status' => 'approved']);

    scanFromThePage($this, 'iphone-b', $this->postJson('/odkey/links')->assertOk()->json());
    scanFromThePage($this, 'iphone-c', $this->postJson('/odkey/links')->assertOk()->json());

    expect(Odkey::devices($this->user))->toHaveCount(3);
});

it('still stops someone making QRs without end, and nobody or nothing else', function () {
    allowLink($this);
    for ($i = 0; $i < 10; $i++) {
        $session = $this->postJson('/odkey/links')->assertOk()->json();
    }
    $this->postJson('/odkey/links')->assertTooManyRequests();

    $this->getJson('/odkey/links/'.$session['code'])->assertOk();
    $this->getJson('/odkey/person')->assertOk();
    $this->actingAs(User::create(['name' => 'Bia', 'email' => 'bia@example.invalid', 'password' => 'x']))->postJson('/odkey/links')->assertOk();

    $this->travel(61)->seconds();
    $this->actingAs($this->user)->postJson('/odkey/links')->assertOk();
});

it('counts each kind of check on its own, and apart from the app\'s own limits', function () {
    Route::get('/app', fn () => 'ok')->middleware(['web', 'throttle:120,1']);
    $approval = ask($this, 'order.refund', ['id' => 1]);
    allowLink($this);
    $session = $this->postJson('/odkey/links')->assertOk()->json();

    $paths = ['/app', '/odkey/person', '/odkey/links/'.$session['code'], '/odkey/approvals/'.$approval->id];
    foreach ($paths as $path) {
        for ($i = 0; $i < 120; $i++) {
            $this->getJson($path)->assertOk();
        }
        $this->getJson($path)->assertTooManyRequests();
    }
    $this->postJson('/odkey/links')->assertOk();
});

it('counts guests by their address when the app lets them in', function () {
    auth()->logout();
    Route::middleware('web')->prefix('open')->group(__DIR__.'/../../routes/odkey.php');
    $from = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip]);

    // Nobody is signed in, so each call fails; it counts all the same.
    for ($i = 0; $i < 10; $i++) {
        $from('192.0.2.1')->getJson('/open/person')->assertServerError();
    }
    for ($i = 0; $i < 10; $i++) {
        $from('192.0.2.1')->postJson('/open/links')->assertServerError();
    }
    $from('192.0.2.1')->postJson('/open/links')->assertTooManyRequests();
    $from('192.0.2.2')->postJson('/open/links')->assertServerError();
});
