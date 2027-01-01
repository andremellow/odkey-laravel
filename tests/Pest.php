<?php

use Illuminate\Support\Facades\DB;
use Odkey\Laravel\Exceptions\ApprovalRequired;
use Odkey\Laravel\Facades\Odkey;
use Odkey\Laravel\Models\OdkeyApproval;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

const PHONES_MIGRATION = __DIR__.'/../database/migrations/2026_12_31_000001_add_phone_keys_and_requests_to_odkey_tables.php';

/** Links the phone in hand as the person's first. */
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

/** Approves, on a phone already linked, that the person links one more. */
function allowLink(object $test): void
{
    try {
        Odkey::startLink($test->user);
    } catch (ApprovalRequired $e) {
        $test->relay->decide($e->approval->id, 'approved');
    }
}

/** Links one more phone, approved on the one already linked, and forgets the calls that took. */
function linkAnother(object $test, string $id): OdkeyDevice
{
    allowLink($test);
    $test->relay->iphoneId = $id;
    $test->travel(1)->seconds(); // linked later, so it is the newest
    $device = linkPhone($test);
    $test->relay->requests = $test->relay->calls = $test->relay->bodies = [];

    return $device;
}

/** Throws once, in place of running the next query with this text. */
function failOn(string $sql, string $message = 'The database went away.'): void
{
    $done = false;
    DB::beforeExecuting(function (string $query) use (&$done, $sql, $message) {
        if (! $done && str_contains($query, $sql)) {
            $done = true;
            throw new RuntimeException($message);
        }
    });
}
