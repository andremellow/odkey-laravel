<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Odkey\Laravel\Odkey;
use Throwable;

class RegisterCommand extends Command
{
    protected $signature = 'odkey:register';

    protected $description = 'Register (or rename) this app on the odkey relay';

    public function handle(Odkey $odkey): int
    {
        try {
            app()->forgetInstance(Odkey::class);
            $result = app(Odkey::class)->register();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Registered %s as "%s" on %s.', $result['id'], $result['name'], config('odkey.relay_url')));

        return self::SUCCESS;
    }
}
