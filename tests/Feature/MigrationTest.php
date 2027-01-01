<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyApprovalRequest;
use Odkey\Laravel\Models\OdkeyDevice;

/* An app that updates the package with phones linked and approvals on their way. */

/** A phone, and an approval in each state. */
function stored(): array
{
    $device = OdkeyDevice::create(['owner_type' => 'user', 'owner_id' => 1, 'link_id' => str_repeat('1', 26), 'iphone_id' => 'iphone-old', 'name' => 'Old',
        'public_key' => 'a key', 'box_public_key' => 'a box', 'short_code' => '123 456', 'linked_at' => now()]);
    foreach (['pending', 'approved', 'consumed'] as $i => $status) {
        OdkeyApproval::create(['id' => str_pad((string) $i, 26, '0'), 'owner_type' => 'user', 'owner_id' => 1, 'device_id' => $device->id, 'action' => 'x.y',
            'payload_hash' => str_repeat('a', 64), 'sealed_hash' => str_repeat('b', 64), 'summary' => 'Do it', 'policy' => 'once', 'ttl_requested' => 60,
            'status' => $status, 'expires_at' => now()->addMinute()]);
    }

    return [DB::table('odkey_devices')->get()->all(), DB::table('odkey_approvals')->orderBy('id')->get()->all()];
}

it('adds the phone\'s key and the requests without changing what is there, and goes back', function () {
    $migration = require PHONES_MIGRATION;
    $migration->down();
    expect(Schema::hasTable('odkey_approval_requests'))->toBeFalse()->and(Schema::hasColumn('odkey_devices', 'call_public_key'))->toBeFalse();
    [$devices, $approvals] = stored();

    $migration->up();
    $empty = ['call_public_key' => null, 'call_key_issued_at' => null];
    expect(array_map(get_object_vars(...), DB::table('odkey_devices')->get()->all()))->toEqual(array_map(fn ($row) => get_object_vars($row) + $empty, $devices))
        ->and(DB::table('odkey_approvals')->orderBy('id')->get()->all())->toEqual($approvals)
        ->and(OdkeyApprovalRequest::count())->toBe(0);

    $migration->down();
    expect(DB::table('odkey_devices')->get()->all())->toEqual($devices)
        ->and(DB::table('odkey_approvals')->orderBy('id')->get()->all())->toEqual($approvals);
});

it('deletes what each phone got together with its approval', function () {
    stored();
    $approval = OdkeyApproval::where('status', 'pending')->sole();
    $approval->requests()->create(['id' => $approval->id, 'device_id' => $approval->device_id, 'sealed_hash' => $approval->sealed_hash, 'expires_at' => now()]);
    $approval->delete();

    expect(OdkeyApprovalRequest::count())->toBe(0);
});
