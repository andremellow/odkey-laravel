<?php

use Odkey\Laravel\Crypto\Signature;
use Odkey\Laravel\Support\Wire;

/*
| The texts of docs/phone-messages/examples.json, built with the package's own code. The relay, the iPhone
| and Android test against the same file. The published package is outside that repository.
*/

it('builds the text of each phone example and checks its signature', function () {
    ['examples' => $examples, 'public_keys' => $keys] = json_decode(
        file_get_contents(__DIR__.'/../../../../docs/phone-messages/examples.json'), true, flags: JSON_THROW_ON_ERROR);
    $requests = collect($examples)->where('kind', 'request')->pluck('input', 'name');
    $pairSecret = random_bytes(32);
    $checked = [];

    foreach ($examples as $example) {
        ['name' => $name, 'kind' => $kind, 'input' => $input, 'text' => $text] = $example;
        $request = $kind === 'answer' ? $requests[$input['request']] : null;
        $built = match ($kind) {
            'http' => Wire::http($input['method'], $input['uri'], $input['timestamp'], $input['nonce'], $input['body']),
            'link_ticket' => Wire::linkTicket($input['service_id'], $input['subject'], $input['code'], $input['expires_at']),
            'link_confirmation' => Wire::linkConfirmation($pairSecret, $input['service_id'], $input['subject'], $input['device_id'], $keys[$input['identity_public_key']]),
            'box' => Wire::box($input['device_id'], $keys[$input['box_public_key']]),
            'request' => Wire::request($input),
            'answer' => isset($request['body']['action_format'])
                ? Wire::actionAnswer($request['id'], $request['from'], hash('sha256', $request['body']['sealed_details']), $input['decision'], $input['ttl_granted'])
                : Wire::response($request['id'], $input['decision'], $input['ttl_granted']),
            'short_code' => Wire::shortCode($keys[$input['service_public_key']], $keys[$input['identity_public_key']]),
            'call_key' => Wire::callKey($input['device_id'], $keys[$input['call_public_key']], $input['issued_at']),
        };

        // The package only gives the confirmation's HMAC, so that is what is compared.
        expect($built)->toBe($kind === 'link_confirmation' ? base64_encode(hash_hmac('sha256', $text, $pairSecret, true)) : $text, $name);
        if (! in_array($kind, ['link_confirmation', 'short_code'], true)) {
            $changed = $text;
            $changed[intdiv(strlen($text), 2)] = chr(ord($text[intdiv(strlen($text), 2)]) ^ 1);

            expect(Signature::verify($text, $example['signature'], $keys[$example['key']]))->toBeTrue($name)
                ->and(Signature::verify($changed, $example['signature'], $keys[$example['key']]))->toBeFalse($name);
        }
        $checked[] = $kind;
    }

    expect(array_count_values($checked))->toEqual([
        'http' => 4, 'link_ticket' => 1, 'link_confirmation' => 1, 'box' => 1, 'request' => 4, 'answer' => 4, 'short_code' => 2, 'call_key' => 1,
    ]);
})->skip(! is_file(__DIR__.'/../../../../docs/phone-messages/examples.json'), 'The examples are only in the repository of the relay.');
