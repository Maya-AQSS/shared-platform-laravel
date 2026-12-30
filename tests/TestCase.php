<?php

declare(strict_types=1);

namespace Tests;

use Maya\Platform\Providers\SharedPlatformServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            SharedPlatformServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        // Como Redis en las apps: serializa y, con `serializable_classes` a false, no
        // devuelve objetos. El almacén `array` a secas los guarda tal cual y lo oculta.
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.stores.array', ['driver' => 'array', 'serialize' => true]);
        $app['config']->set('cache.serializable_classes', false);
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
    }
}
