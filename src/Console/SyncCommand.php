<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Odkey\Laravel\Odkey;

class SyncCommand extends Command
{
    protected $signature = 'odkey:sync';

    protected $description = 'Send the ODKey Control Center and the relay what they missed while they were down (runs every minute by itself)';

    public function handle(Odkey $odkey): int
    {
        $waiting = $odkey->sync();
        $this->components->info($waiting === 0 ? 'Everything arrived.' : "$waiting still waiting.");

        return self::SUCCESS;
    }
}
