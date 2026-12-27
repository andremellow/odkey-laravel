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
            if (app(Odkey::class)->isConnected()) {
                return $this->refreshName(app(Odkey::class));
            }
            $result = app(Odkey::class)->register();
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Registered %s as "%s" on %s.', $result['id'], $result['name'], config('odkey.relay_url')));

        return self::SUCCESS;
    }

    /** The ODKey Control Center registers and names this app. A deploy doesn't fail because the Control Center is down. */
    private function refreshName(Odkey $odkey): int
    {
        try {
            $service = $odkey->service()['service'];
            $this->components->info(sprintf('This app is "%s" (%s) in the ODKey Control Center.', $service['name'], $service['status']));
        } catch (Throwable $e) {
            $this->components->warn('Nothing to register: the ODKey Control Center does that. Its name could not be read now. '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
