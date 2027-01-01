<?php

use Illuminate\Support\Facades\Blade;
use Odkey\Laravel\Exceptions\ApprovalDenied;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Exceptions\NoDeviceLinked;
use Odkey\Laravel\Exceptions\RelayError;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Tests\Support\FakeRelay;
use Odkey\Laravel\Tests\Support\User;

beforeEach(function () {
    $this->relay = FakeRelay::install();
    Odkey::register();
    $this->user = User::create(['name' => 'Ana', 'email' => 'ana@example.invalid', 'password' => 'x']);
});

function phoneForWording(object $test): OdkeyDevice
{
    $session = Odkey::startLink($test->user);
    $test->relay->scan($session->url);

    return Odkey::completeLink($test->user, $session->code);
}

function approvalAskedBy(Closure $action): OdkeyApproval
{
    try {
        $action();
    } catch (ApprovalRequired $e) {
        return $e->approval;
    }
    throw new RuntimeException('expected ApprovalRequired');
}

it('says phone on the devices screen, and where to scan', function () {
    expect(Blade::render('<x-odkey::devices />'))
        ->toContain('Link a phone')
        ->toContain('Open odkey on your phone, go to Settings › Link an app, and scan this code.')
        ->not->toContain('iPhone');
});

it('lets the app translate the name of a phone that has none', function () {
    app('translator')->addLines(['*.Phone' => 'Celular'], 'en');

    expect(Blade::render('<x-odkey::devices />'))->toContain('phone: "Celular"')->toContain('d.name || t.phone');
});

it('says phone when an approval is needed, denied or impossible', function () {
    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))
        ->toThrow(NoDeviceLinked::class, 'Link your phone on your account page in this app first.');

    phoneForWording($this);
    $refund = fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it');
    expect($refund)->toThrow(ApprovalRequired::class, 'Approve this on your phone.');

    $this->relay->decide($this->relay->latestRequest()['id'], 'denied');
    expect($refund)->toThrow(ApprovalDenied::class, 'Denied on the phone.');
});

it('says phone in what it asks before linking another one or removing one with no name', function () {
    $device = phoneForWording($this);
    $device->update(['name' => null]);

    expect(approvalAskedBy(fn () => Odkey::startLink($this->user))->summary)->toBe('Link another phone to this account')
        ->and(approvalAskedBy(fn () => Odkey::unlink($this->user, $device))->summary)->toBe('Remove this phone from this account');
});

it('says phone when a key does not match', function () {
    $other = FakeRelay::spki(openssl_pkey_new(['ec' => ['curve_name' => 'prime256v1']]));

    $session = Odkey::startLink($this->user);
    $this->relay->scan($session->url, $other);
    expect(fn () => Odkey::completeLink($this->user, $session->code))
        ->toThrow(RelayError::class, "The phone's key did not match the link code. Nothing was linked.");

    $this->relay->swappedBox = $other;
    phoneForWording($this);
    expect(fn () => Odkey::authorize($this->user, 'order.refund', ['id' => 1], 'Do it'))
        ->toThrow(RelayError::class, "The phone's encryption key did not match the phone. Nothing was sent.");
});
