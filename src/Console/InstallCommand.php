<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\Exceptions\ControlCenterError;
use Odkey\Laravel\Exceptions\OdkeyNotConfigured;
use Odkey\Laravel\Models\OdkeyDevice;
use Odkey\Laravel\Odkey;

/**
 * Makes this app's odkey identity and writes it to .env. Run once per app (not per user, not per
 * package): every package in the app that uses odkey shares it.
 */
class InstallCommand extends Command
{
    protected $signature = 'odkey:install {code? : Install code from the ODKey Control Center} {--name= : Name the iPhone shows (defaults to APP_NAME)} {--force : Replace an existing identity}';

    protected $description = 'Create this app\'s odkey identity (key in .env) and register it on the relay';

    public function handle(): int
    {
        if (filled($this->argument('code'))) {
            return $this->installWithCode();
        }

        if (filled(config('odkey.service.key')) && ! $this->option('force')) {
            $this->components->info('This app already has an odkey identity ('.config('odkey.service.id').'). Use --force to replace it: every linked iPhone would have to link again.');

            return self::SUCCESS;
        }

        [$key] = ServiceKey::generate();
        $values = [
            'ODKEY_SERVICE_ID' => 'svc-'.Str::lower(bin2hex(random_bytes(8))),
            'ODKEY_SERVICE_NAME' => $this->option('name') ?: config('app.name', 'Laravel'),
            'ODKEY_SERVICE_KEY' => $key,
        ];

        $env = $this->laravel->environmentFilePath();
        if (! is_writable($env)) {
            $this->components->warn('Could not write .env. Add these to the environment (keep ODKEY_SERVICE_KEY secret):');
            foreach ($values as $name => $value) {
                $this->line($name.'='.($name === 'ODKEY_SERVICE_KEY' ? '<generated, see below>' : $value));
            }
            $this->line('ODKEY_SERVICE_KEY='.$key);

            return self::FAILURE;
        }

        $contents = file_get_contents($env);
        foreach ($values as $name => $value) {
            $line = $name.'='.(str_contains($value, ' ') ? '"'.$value.'"' : $value);
            $contents = preg_match("/^{$name}=.*$/m", $contents)
                ? preg_replace("/^{$name}=.*$/m", $line, $contents)
                : rtrim($contents)."\n".$line."\n";
        }
        file_put_contents($env, $contents);

        foreach ($values as $name => $value) {
            config(['odkey.service.'.Str::of($name)->after('ODKEY_SERVICE_')->lower() => $value]);
        }
        $this->components->info('Wrote ODKEY_SERVICE_ID, ODKEY_SERVICE_NAME and ODKEY_SERVICE_KEY to .env. Keep the key out of the repository; in production put it in the environment.');

        $registered = $this->call('odkey:register');
        if ($registered === self::SUCCESS) {
            $this->nextSteps([
                'A page, behind your sign-in, with <x-odkey::devices />. Each person opens it and scans its QR with the odkey app.',
                'The actions that need an approval: Odkey::authorize() or the odkey.approve middleware.',
            ]);
        }

        return $registered;
    }

    /** The service was created in the ODKey Control Center. The key is made here and kept encrypted in the database. */
    private function installWithCode(): int
    {
        try {
            $this->laravel->forgetInstance(Odkey::class);
            $identity = $this->laravel->make(Odkey::class)->connect($this->argument('code'), (bool) $this->option('force'));
        } catch (ControlCenterError $e) {
            $this->components->error(match ($e->error) {
                'code_not_found' => 'The ODKey Control Center doesn\'t know this code. Copy it again.',
                'code_expired' => 'This code is more than an hour old. Make a new one in the ODKey Control Center.',
                'code_used' => 'This code was already used by another installation. Make a new one in the ODKey Control Center.',
                'key_mismatch' => 'This service is already installed with another key, and a key never changes. If that key is lost, create a new service in the ODKey Control Center.',
                'wrong_relay' => 'The ODKey Control Center works with another relay. Check ODKEY_RELAY_URL.',
                'too_many_requests' => 'Too many tries. Wait a minute and run it again.',
                'no_answer' => 'The ODKey Control Center did not answer. Run the same command again: the code still works.',
                'invalid_signature' => 'The ODKey Control Center refused the signature. Check that ODKEY_CONTROL_CENTER_URL is its exact address.',
                'timestamp_out_of_window' => 'This server\'s clock is wrong by more than 30 seconds. Fix it and run the command again.',
                default => $e->getMessage(),
            });

            return self::FAILURE;
        } catch (OdkeyNotConfigured $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf('Installed as "%s" (%s).', $identity->name, $identity->service_id));
        if (OdkeyDevice::active()->exists()) {
            $this->components->info('Some people already have a phone linked. Run php artisan odkey:register-linked to register them in the ODKey Control Center; nobody has to scan again.');
        }
        $this->nextSteps([
            'A screen where your administrators choose who approves: Odkey::registerPerson($user), cancelPerson and replacePhone.',
            'A page, behind your sign-in, with <x-odkey::devices />. Each person opens it and scans its QR with the odkey app.',
            'The actions that need an approval: Odkey::authorize() or the odkey.approve middleware.',
        ]);

        return self::SUCCESS;
    }

    /** @param  array<int, string>  $parts */
    private function nextSteps(array $parts): void
    {
        $this->line('  Now build this in your app. Nobody scans anything on odkey\'s site: the QR is on your own page.');
        $this->components->bulletList($parts);
        $this->line('  Examples to copy: vendor/odkey/laravel/README.md, "What you build".');
        $this->newLine();
    }
}
