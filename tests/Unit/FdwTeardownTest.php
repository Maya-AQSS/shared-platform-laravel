<?php

declare(strict_types=1);

use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Maya\Platform\Support\FdwTeardown;
use Maya\Platform\Support\RegistersFdwBootstrap;
use Tests\Support\FakePgsqlConnection;
use Tests\Support\UsesPostgres;

// En las pruebas Laravel no emite CommandStarting: sin WithConsoleEvents no se vería un borrado
// hecho al arrancar el comando, antes de confirmarlo.
uses(UsesPostgres::class, WithConsoleEvents::class);

const FAKE_DROPS = [
    'DROP FOREIGN TABLE IF EXISTS "users_fdw" CASCADE',
    'DROP VIEW IF EXISTS "teams" CASCADE',
];

function registerFdwBootstrap(): void
{
    Broadcast::shouldReceive('routes');
    Auth::spy();
    RegistersFdwBootstrap::register(new class(app()) extends ServiceProvider {});
}

/** @return list<string> */
function relationsInPublic(): array
{
    return array_column(DB::select("SELECT relname FROM pg_class WHERE relnamespace = 'public'::regnamespace
        AND relkind IN ('r', 'v', 'f') ORDER BY relname"), 'relname');
}

afterEach(function (): void {
    FreshCommand::prohibit(false);
    WipeCommand::prohibit(false);
});

it('no hace nada en una conexión que no es pgsql', function (): void {
    DB::connection()->statement('CREATE VIEW v_uno AS SELECT 1');

    FdwTeardown::dropAllInPublicSchema();

    expect(DB::select('SELECT * FROM v_uno'))->toHaveCount(1);
});

it('borra las tablas foráneas y después las vistas, en la conexión indicada', function (): void {
    FakePgsqlConnection::register('odoo');

    FdwTeardown::dropAllInPublicSchema('odoo');

    expect(DB::connection('odoo')->drops())->toBe(FAKE_DROPS);
});

it('db:wipe limpia las FDW de la conexión de --database', function (): void {
    FakePgsqlConnection::register('otra');
    FakePgsqlConnection::register('principal');
    config(['database.default' => 'principal']);
    registerFdwBootstrap();

    $this->artisan('db:wipe', ['--database' => 'otra'])->assertExitCode(0);

    // db:wipe cierra la conexión al acabar, pero el objeto es el mismo.
    expect(array_slice(DB::connection('otra')->drops(), 0, 2))->toBe(FAKE_DROPS)
        ->and(DB::connection('principal')->statements)->toBe([]);
});

it('no borra nada si se cancela en producción', function (string $command): void {
    FakePgsqlConnection::register('principal');
    config(['database.default' => 'principal']);
    registerFdwBootstrap();
    app()->detectEnvironment(fn () => 'production');

    $this->artisan($command, ['--no-interaction' => true])->expectsOutputToContain('Command cancelled')->assertExitCode(1);

    expect(DB::connection('principal')->statements)->toBe([]);
})->with(['migrate:fresh', 'db:wipe']);

it('no borra nada si la app ha prohibido el comando, aunque lleve --force', function (string $command): void {
    FakePgsqlConnection::register('principal');
    config(['database.default' => 'principal']);
    registerFdwBootstrap();
    FreshCommand::prohibit();
    WipeCommand::prohibit();

    $this->artisan($command, ['--force' => true])->assertExitCode(1);

    expect(DB::connection('principal')->statements)->toBe([]);
})->with(['migrate:fresh', 'db:wipe']);

it('migrate:fresh deja la base limpia de vistas y tablas foráneas', function (): void {
    $this->setUpPostgres();
    registerFdwBootstrap();
    $this->artisan('migrate:install')->assertExitCode(0);
    DB::unprepared("
        CREATE EXTENSION postgres_fdw;
        CREATE SERVER s FOREIGN DATA WRAPPER postgres_fdw;
        CREATE FOREIGN TABLE users_fdw (id text) SERVER s;
        CREATE VIEW users AS SELECT id FROM users_fdw;
        CREATE TABLE datos (id int);
        CREATE VIEW v_datos AS SELECT id FROM datos;
    ");

    $this->artisan('migrate:fresh', ['--path' => __DIR__, '--realpath' => true])->assertExitCode(0);

    expect(relationsInPublic())->toBe(['migrations']);
});

it('respeta las vistas que son de una extensión', function (): void {
    $this->setUpPostgres();
    DB::unprepared('CREATE EXTENSION pg_stat_statements; CREATE VIEW propia AS SELECT 1 AS uno;');

    FdwTeardown::dropAllInPublicSchema();

    expect(relationsInPublic())->toContain('pg_stat_statements')->not->toContain('propia');
});
