<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Odkey\Laravel\Exceptions\NoSeatAvailable;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Odkey;
use RuntimeException;

/** For an app that used odkey before the ODKey Control Center existed. Safe to repeat. */
class RegisterLinkedCommand extends Command
{
    protected $signature = 'odkey:register-linked';

    protected $description = 'Register in the ODKey Control Center everyone who already has a phone linked';

    public function handle(Odkey $odkey): int
    {
        $registered = $failed = 0;
        $owners = OdkeyDevice::active()->select(['owner_type', 'owner_id'])->distinct()->get();

        foreach ($owners as $row) {
            $owner = $row->owner;
            $label = $row->owner_type.' '.$row->owner_id;
            if ($owner === null) {
                $this->components->warn("$label no longer exists. Its phone stays unregistered.");

                continue;
            }
            // Someone cancelled or released since then stays that way.
            $person = $odkey->person($owner);
            if ($person !== null && ($person->isCancelled() || $person->isReleased())) {
                continue;
            }

            try {
                $odkey->registerPerson($owner)->pending ? $failed++ : $registered++;
            } catch (NoSeatAvailable $e) {
                $this->components->error($e->getMessage());
                $failed++;
                break;
            } catch (RuntimeException $e) {
                $this->components->error("$label: {$e->getMessage()}");
                $failed++;
            }
        }
        $this->components->info("Registered: $registered. Not yet: $failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
