<?php

namespace Odkey\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Odkey\Laravel\Crypto\ServiceKey;

/**
 * Makes this app's odkey identity and writes it to .env. Run once per app (not per user, not per
 * package): every package in the app that uses odkey shares it.
 */
class InstallCommand extends Command
{
    protected $signature = 'odkey:install {--name= : Name the iPhone shows (defaults to APP_NAME)} {--force : Replace an existing identity}';

    protected $description = 'Create this app\'s odkey identity (key in .env) and register it on the relay';

    public function handle(): int
    {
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

        return $this->call('odkey:register');
    }
}
