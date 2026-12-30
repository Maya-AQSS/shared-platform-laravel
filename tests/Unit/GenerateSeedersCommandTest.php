<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Maya\Platform\Console\Commands\GenerateSeedersFromDatabase;
use Tests\Support\FakePgsqlConnection;
use Tests\Support\UsesPostgres;

uses(UsesPostgres::class);

beforeEach(function (): void {
    $this->databasePath = sys_get_temp_dir().'/l13-seeders-'.bin2hex(random_bytes(4));
    File::makeDirectory($this->databasePath.'/seeders', recursive: true);
    app()->useDatabasePath($this->databasePath);
});

afterEach(fn () => File::deleteDirectory($this->databasePath));

/** Genera el snapshot en una subcarpeta propia de la prueba y devuelve la clase de su seeder maestro. */
function generateSnapshot(array $options = []): string
{
    $path = 'Snapshot'.bin2hex(random_bytes(4));
    test()->artisan('db:generate-seeders', ['--path' => $path] + $options)->assertExitCode(0);

    foreach (File::files(database_path("seeders/{$path}")) as $file) {
        $file->getExtension() === 'php' && require_once $file->getPathname();
    }

    return "Database\\Seeders\\{$path}\\DatabaseSnapshotSeeder";
}

function restoreSnapshot(string $seeder): void
{
    app($seeder)->setContainer(app())->__invoke();
}

it('command is registered in the artisan kernel', function (): void {
    $commands = Artisan::all();

    expect($commands)->toHaveKey('db:generate-seeders');
    expect($commands['db:generate-seeders'])->toBeInstanceOf(GenerateSeedersFromDatabase::class);
});

it('command fails in production environment', function (): void {
    $this->app['env'] = 'production';

    $this->artisan('db:generate-seeders')->assertExitCode(1);
});

it('command fails on non-pgsql connection', function (): void {
    // Default test env uses sqlite — command should reject it
    $this->artisan('db:generate-seeders')->assertExitCode(1);
});

it('tiene las opciones documentadas', function (): void {
    $definition = Artisan::all()['db:generate-seeders']->getDefinition();

    expect($definition->getOption('path')->getDefault())->toBe('Snapshot')
        ->and($definition->getOption('chunk')->getDefault())->toBe('100')
        ->and($definition->getOption('exclude')->isArray())->toBeTrue()
        ->and($definition->hasOption('connection'))->toBeTrue();
});

it('rechaza una ruta que no es una subcarpeta con nombre de namespace', function (string $path): void {
    FakePgsqlConnection::register('principal');
    config(['database.default' => 'principal']);
    File::put($this->databasePath.'/seeders/DatabaseSeeder.php', 'propio');
    File::put($this->databasePath.'/otro.txt', 'propio');

    $this->artisan('db:generate-seeders', ['--path' => $path])
        ->expectsOutputToContain('--path')
        ->assertExitCode(1);

    expect(File::exists($this->databasePath.'/seeders/DatabaseSeeder.php'))->toBeTrue()
        ->and(File::exists($this->databasePath.'/otro.txt'))->toBeTrue();
})->with(['/', '..', 'Snapshot/../..', '.', 'con-guion', '1Snapshot']);

it('no sustituye una carpeta que no ha generado él', function (): void {
    $this->setUpPostgres();
    DB::unprepared('CREATE TABLE notas (id int PRIMARY KEY)');
    File::makeDirectory($this->databasePath.'/seeders/Demo');
    File::put($this->databasePath.'/seeders/Demo/NotasSeeder.php', 'propio');

    $this->artisan('db:generate-seeders', ['--path' => 'Demo'])->assertExitCode(1);

    expect(File::get($this->databasePath.'/seeders/Demo/NotasSeeder.php'))->toBe('propio');
});

it('conserva el snapshot anterior si falla al generar el nuevo', function (): void {
    $this->setUpPostgres();
    DB::unprepared("CREATE TABLE notas (id int PRIMARY KEY, texto text); INSERT INTO notas VALUES (1, 'uno')");
    $this->artisan('db:generate-seeders')->assertExitCode(0);
    $before = File::get($this->databasePath.'/seeders/Snapshot/NotasTableSeeder.php');
    DB::listen(fn ($query) => str_contains($query->sql, 'from "notas"') && throw new RuntimeException('se corta a medias'));

    expect(fn () => $this->artisan('db:generate-seeders')->run())->toThrow(RuntimeException::class, 'se corta a medias');

    expect(File::get($this->databasePath.'/seeders/Snapshot/NotasTableSeeder.php'))->toBe($before)
        ->and(File::directories($this->databasePath.'/seeders'))->toBe([$this->databasePath.'/seeders/Snapshot']);
});

it('no dice que ha acabado bien si no puede dejar el volcado en su sitio', function (): void {
    $this->setUpPostgres();
    DB::unprepared("CREATE TABLE notas (id int PRIMARY KEY); INSERT INTO notas VALUES (1)");
    File::partialMock()->shouldReceive('moveDirectory')->once()->andReturnFalse();

    $this->artisan('db:generate-seeders')->expectsOutputToContain('Snapshot.nuevo')->assertExitCode(1);
});

it('restaura los datos exactos, también con referencias a filas posteriores', function (): void {
    $this->setUpPostgres();
    DB::unprepared(<<<'SQL'
        CREATE TABLE personas (id serial PRIMARY KEY, nombre text, jefe_id int REFERENCES personas, equipo_id int NOT NULL, foto bytea);
        CREATE TABLE equipos (id serial PRIMARY KEY, lider_id int REFERENCES personas);
        BEGIN;
        SET CONSTRAINTS ALL DEFERRED;
        INSERT INTO equipos (lider_id) VALUES (NULL);
        INSERT INTO personas (nombre, jefe_id, equipo_id, foto) VALUES
            (E'línea uno\n  línea dos\r\n\ttabulada', NULL, 1, '\x00ff'),
            (E'comilla '' barra \\ dólar $x', 1, 1, NULL),
            ('', 1, 1, NULL);
        UPDATE personas SET jefe_id = 3 WHERE id = 1;
        UPDATE equipos SET lider_id = 3;
        COMMIT;
        ALTER TABLE personas ADD FOREIGN KEY (equipo_id) REFERENCES equipos;
        SQL);
    $rows = fn (): array => [
        DB::select("SELECT id, nombre, jefe_id, equipo_id, encode(foto, 'hex') AS foto FROM personas ORDER BY id"),
        DB::select('SELECT * FROM equipos ORDER BY id'),
    ];
    $constraints = fn (): array => DB::select("SELECT conname, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE contype = 'f' ORDER BY conname");
    [$data, $foreignKeys] = [$rows(), $constraints()];
    $seeder = generateSnapshot(['--chunk' => 1]);

    DB::statement("UPDATE personas SET nombre = 'cambiado', jefe_id = NULL");
    DB::statement('DELETE FROM personas WHERE id = 2');
    restoreSnapshot($seeder);

    expect($rows())->toEqual($data)
        ->and($constraints())->toEqual($foreignKeys)
        ->and(DB::selectOne("INSERT INTO equipos DEFAULT VALUES RETURNING id")->id)->toBe(2);
});

it('restaura en la conexión que se volcó, no en la conexión por defecto', function (): void {
    $this->setUpPostgres();
    DB::unprepared("CREATE TABLE notas (id int PRIMARY KEY, texto text); INSERT INTO notas VALUES (1, 'uno')");
    $seeder = generateSnapshot(['--connection' => 'pgsql']);
    DB::table('notas')->delete();
    config(['database.default' => 'sqlite']);

    restoreSnapshot($seeder);

    expect(DB::connection('pgsql')->table('notas')->value('texto'))->toBe('uno');
});

it('con --exclude no vuelca la tabla, y al restaurar no la vacía', function (): void {
    $this->setUpPostgres();
    DB::unprepared("
        CREATE TABLE notas (id int PRIMARY KEY);
        CREATE TABLE avisos (id int PRIMARY KEY, nota_id int REFERENCES notas);
        INSERT INTO notas VALUES (1); INSERT INTO avisos VALUES (1, 1);
    ");
    $seeder = generateSnapshot(['--exclude' => ['avisos']]);

    expect((new ReflectionClassConstant($seeder, 'TABLES'))->getValue())->toBe(['notas'])
        ->and(fn () => restoreSnapshot($seeder))->toThrow(Illuminate\Database\QueryException::class, 'avisos')
        ->and(DB::table('avisos')->count())->toBe(1)
        ->and(DB::table('notas')->count())->toBe(1);
});
