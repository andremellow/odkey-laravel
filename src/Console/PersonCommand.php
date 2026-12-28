<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Odkey\Laravel\Odkey;
use RuntimeException;

/**
 * For whoever has the server: the first administrator, and the one who lost their phone when nobody
 * else can approve. There is no way here to stop requiring a phone.
 */
class PersonCommand extends Command
{
    protected $signature = 'odkey:person {do : register, cancel or new-phone} {id : The user\'s id} {--model= : Defaults to the model that signs in}';

    protected $description = 'Register or cancel a person, or cut a lost phone, from the server';

    public function handle(Odkey $odkey): int
    {
        $model = $this->option('model') ?: config('auth.providers.users.model');
        $owner = $model::query()->find($this->argument('id'));
        if ($owner === null) {
            $this->components->error("No $model with id {$this->argument('id')}.");

            return self::FAILURE;
        }

        try {
            $done = match ($this->argument('do')) {
                'register' => $odkey->registerPerson($owner)->pending
                    ? 'The ODKey Control Center did not answer. The registration goes on by itself.'
                    : 'Registered. Now the person signs in to this app and scans the QR on its page with <x-odkey::devices />.',
                'cancel' => $odkey->cancelPerson($owner)->pending
                    ? 'Blocked here. The ODKey Control Center did not answer; it is told later.'
                    : 'Cancelled. The seat is free.',
                'new-phone' => $this->newPhone($odkey, $owner),
                default => null,
            };
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        if ($done === null) {
            $this->components->error('Use register, cancel or new-phone.');

            return self::INVALID;
        }
        $this->components->info($done);

        return self::SUCCESS;
    }

    private function newPhone(Odkey $odkey, $owner): string
    {
        if ($odkey->cutPhones($owner) === 0) {
            throw new RuntimeException($owner::class.' '.$owner->getKey().' has no phone linked: nothing was cut. Check the id and --model.');
        }

        return 'The old phones are cut. Now the person signs in to this app and scans the QR on its page with <x-odkey::devices />.';
    }
}
