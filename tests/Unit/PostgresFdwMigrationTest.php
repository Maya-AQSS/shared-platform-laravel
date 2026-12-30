<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Maya\Platform\Database\PostgresFdwMigration;
use Tests\Support\UsesPostgres;

uses(UsesPostgres::class);

afterEach(fn () => File::deleteDirectory(sys_get_temp_dir().'/l13-fdw'));

/** Migración en un directorio temporal, para ejecutarla con el `migrate` de Laravel. */
function migrationPath(string $up): string
{
    $dir = sys_get_temp_dir().'/l13-fdw/'.bin2hex(random_bytes(4));
    File::makeDirectory($dir, recursive: true);
    file_put_contents($dir.'/2026_01_01_000000_fdw.php', <<<PHP
        <?php
        use Maya\Platform\Database\PostgresFdwMigration;
        return new class extends Illuminate\Database\Migrations\Migration {
            public function up(): void { {$up} }
        };
        PHP);

    return $dir;
}

/** Opciones guardadas en PostgreSQL. @return array{server: array<string, string>, mapping: array<string, string>} */
function fdwOptions(string $server): array
{
    $row = DB::selectOne("
        SELECT (SELECT json_object_agg(option_name, option_value) FROM pg_options_to_table(srvoptions)) AS server,
               (SELECT json_object_agg(option_name, option_value) FROM pg_options_to_table(umoptions)) AS mapping
          FROM pg_foreign_server s JOIN pg_user_mappings m ON m.srvid = s.oid WHERE s.srvname = ?
    ", [$server]);

    return ['server' => json_decode($row->server, true), 'mapping' => json_decode($row->mapping, true)];
}

it('falla si no puede activar la extensión, en vez de seguir sin ella', function (): void {
    DB::shouldReceive('statement')->andThrow(new RuntimeException('permission denied to create extension'));

    expect(fn () => PostgresFdwMigration::ensurePostgresFdwExtension('users'))
        ->toThrow(RuntimeException::class, 'Cannot activate postgres_fdw (users)');
});

it('no enseña la contraseña si falla el user mapping', function (): void {
    DB::shouldReceive('statement')->andReturnUsing(fn (string $sql) => str_contains($sql, 'USER MAPPING')
        ? throw new QueryException('pgsql', $sql, [], new PDOException('permission denied'))
        : true);

    try {
        PostgresFdwMigration::createFdwServerWithUserMapping('s', 'h', '5432', 'd', 'u', 'clave-secreta');
        $this->fail('No ha lanzado');
    } catch (RuntimeException $e) {
        expect((string) $e)->toContain('user mapping of s')->not->toContain('clave-secreta')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('escapa los literales como PostgreSQL: la comilla se dobla y la barra no se toca', function (): void {
    expect(PostgresFdwMigration::escapeSqlLiteral("a'b\\c"))->toBe("a''b\\c");
});

// ─── Con PostgreSQL ───────────────────────────────────────────────────────────

it('deja la migración sin aplicar si falta la extensión y no se puede crear', function (): void {
    $this->setUpPostgres();
    DB::statement("ALTER SCHEMA public OWNER TO {$this->pgAppRole}");
    config(['database.default' => 'pgsql_app']);
    $path = migrationPath("PostgresFdwMigration::ensurePostgresFdwExtension();");

    expect(fn () => $this->artisan('migrate', ['--path' => $path, '--realpath' => true])->run())
        ->toThrow(RuntimeException::class, 'Cannot activate postgres_fdw');

    expect(DB::table('migrations')->count())->toBe(0);
});

it('conserva la vista aunque no se puedan ajustar los permisos', function (): void {
    $this->setUpPostgres();
    $this->usePgAppRole();
    config(['database.connections.pgsql.username' => 'l13_no_existe']);
    $path = migrationPath("
        PostgresFdwMigration::createFdwServerWithUserMapping('s', 'h', '5432', 'd', 'u', 'p');
        PostgresFdwMigration::createForeignTableWithPassThroughView('users', 'id text', 'id', 's', 'public', 'v_users');
    ");

    $this->artisan('migrate', ['--path' => $path, '--realpath' => true])->assertExitCode(0);

    expect(DB::table('migrations')->count())->toBe(1)
        ->and(DB::selectOne("SELECT to_regclass('public.users') IS NOT NULL AS ok")->ok)->toBeTrue();
});

it('avisa si la app puede seguir escribiendo después del REVOKE', function (string $grant, bool $warns): void {
    $this->setUpPostgres();
    DB::unprepared("CREATE TABLE users_fdw (id int); GRANT INSERT ON users_fdw TO {$this->pgAppRole}; {$grant}");
    config(['database.connections.pgsql.username' => $this->pgAppRole]);
    $log = Log::spy();

    PostgresFdwMigration::revokeAppUserWriteOnFdwRelation('users_fdw');

    $warns
        ? $log->shouldHaveReceived('warning')->once()->with("FDW: {$this->pgAppRole} can still write to users_fdw after the REVOKE")
        : $log->shouldNotHaveReceived('warning');
})->with([
    'solo tenía el suyo' => ['', false],
    'le llega por PUBLIC' => ['GRANT UPDATE ON users_fdw TO PUBLIC', true],
]);

it('guarda la contraseña tal cual, al crear y al cambiarla', function (string $password): void {
    $this->setUpPostgres();
    $this->usePgAppRole();

    PostgresFdwMigration::createFdwServerWithUserMapping('s', 'viejo', '5432', "d'b", 'u', $password);
    expect(fdwOptions('s')['mapping']['password'])->toBe($password);

    PostgresFdwMigration::createFdwServerWithUserMapping('s', "ho'st", '5433', "d'b", 'u2', $password.'2');
    expect(fdwOptions('s'))->toEqual([
        'server' => ['host' => "ho'st", 'port' => '5433', 'dbname' => "d'b"],
        'mapping' => ['user' => 'u2', 'password' => $password.'2'],
    ]);
})->with(['comilla' => ["cla've"], 'barra' => ['cla\\ve'], 'dólares' => ['a$$b']]);

it('añade al servidor la opción que le falte', function (): void {
    $this->setUpPostgres();
    $this->usePgAppRole();
    DB::statement("CREATE SERVER s FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host 'h')");

    PostgresFdwMigration::createFdwServerWithUserMapping('s', 'h', '5432', 'd', 'u', 'p');

    expect(fdwOptions('s')['server'])->toEqual(['host' => 'h', 'port' => '5432', 'dbname' => 'd']);
});

it('no toca un servidor de otro usuario y avisa, sin valores, de lo que difiere', function (): void {
    $this->setUpPostgres();
    $this->usePgAppRole();
    DB::connection('pgsql')->unprepared("
        CREATE SERVER s FOREIGN DATA WRAPPER postgres_fdw OPTIONS (host 'h', port '5432', dbname 'd');
        CREATE USER MAPPING FOR {$this->pgAppRole} SERVER s OPTIONS (user 'u', password 'buena');
        GRANT USAGE ON FOREIGN SERVER s TO {$this->pgAppRole};
    ");
    Log::spy();

    PostgresFdwMigration::createFdwServerWithUserMapping('s', 'h', '5432', 'd', 'u', 'buena');
    Log::shouldNotHaveReceived('warning');

    PostgresFdwMigration::createFdwServerWithUserMapping('s', 'otro', '5432', 'd', 'u', 'distinta');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['options' => ['host', 'password']]);
    expect(fdwOptions('s'))->toMatchArray(['mapping' => ['user' => 'u', 'password' => 'buena']]);
});
