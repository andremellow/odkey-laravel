<?php

namespace Odkey\Laravel\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Odkey\Laravel\Crypto\ServiceKey;
use Odkey\Laravel\OdkeyServiceProvider;
use Orchestra\Testbench\TestCase as Base;

abstract class TestCase extends Base
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [OdkeyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // Generated for each test run, never written anywhere.
        [$key] = ServiceKey::generate();
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('odkey.relay_url', 'https://relay.test');
        $app['config']->set('odkey.service', ['id' => 'svc-test', 'name' => 'Test App', 'key' => $key]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database');
    }
}
