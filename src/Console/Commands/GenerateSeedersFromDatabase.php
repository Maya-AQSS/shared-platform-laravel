<?php

declare(strict_types=1);

namespace Maya\Platform\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Genera seeders funcionales a partir de los datos reales de la BD (snapshot).
 *
 * Produce database/seeders/<Path>/ con un seeder por tabla (inserts en chunks)
 * más un seeder maestro que trunca, siembra en orden de dependencias FK y
 * resetea las secuencias. Solo tablas base de Postgres: las foreign tables
 * (FDW) y las vistas quedan fuera automáticamente.
 *
 * Restaurar: php artisan db:seed --class="Database\Seeders\Snapshot\DatabaseSnapshotSeeder"
 */
#[Signature('db:generate-seeders
    {--connection= : Conexión de BD a volcar (por defecto la default)}
    {--path=Snapshot : Subcarpeta dentro de database/seeders donde escribir}
    {--exclude=* : Tablas adicionales a excluir}
    {--chunk=100 : Filas por sentencia insert}')]
#[Description('Genera seeders a partir de los datos actuales de la base de datos (solo no-producción)')]
class GenerateSeedersFromDatabase extends Command
{
    /** Tablas de infraestructura que nunca forman parte del snapshot. */
    private const DEFAULT_EXCLUDES = [
        'migrations',
        'jobs',
        'job_batches',
        'failed_jobs',
        'sessions',
        'cache',
        'cache_locks',
        'password_reset_tokens',
    ];

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No disponible en producción.');

            return self::FAILURE;
        }

        $path = trim((string) $this->option('path'), '/');
        // Es una carpeta que se sustituye entera y parte de un namespace: ni `/`, ni `..`, ni guiones.
        if (preg_match('#^[A-Za-z_]\w*(/[A-Za-z_]\w*)*$#D', $path) !== 1) {
            $this->error('--path tiene que ser una subcarpeta de database/seeders con nombre válido para un namespace (p. ej. Snapshot).');

            return self::FAILURE;
        }

        $connectionName = $this->option('connection') ?: null;
        $connection = DB::connection($connectionName);

        if ($connection->getDriverName() !== 'pgsql') {
            $this->error('Este comando solo soporta conexiones pgsql.');

            return self::FAILURE;
        }

        $excludes = array_merge(self::DEFAULT_EXCLUDES, (array) $this->option('exclude'));
        $tables = $this->sortByForeignKeys($connection, $this->baseTables($connection, $excludes));

        if ($tables === []) {
            $this->warn('No hay tablas base que volcar.');

            return self::SUCCESS;
        }

        $namespace = 'Database\\Seeders\\'.str_replace('/', '\\', $path);
        $dir = database_path('seeders/'.$path);

        if (File::isDirectory($dir) && ! File::isEmptyDirectory($dir) && ! File::exists($dir.'/DatabaseSnapshotSeeder.php')) {
            $this->error("database/seeders/{$path} tiene ficheros que no ha generado este comando: usa otro --path.");

            return self::FAILURE;
        }

        $chunkSize = max(1, (int) $this->option('chunk'));
        $seeded = [];
        // Se genera aparte y se cambia al final: si algo falla, el snapshot anterior sigue ahí.
        $newDir = $dir.'.nuevo';
        File::deleteDirectory($newDir);
        File::makeDirectory($newDir, 0755, true);

        try {
            foreach ($tables as $table) {
                $rows = $this->dumpTableSeeder($connection, $table, $newDir, $namespace, $chunkSize, $connectionName);
                if ($rows > 0) {
                    $seeded[$table] = Str::studly($table).'TableSeeder';
                }
                $this->line(sprintf('  %s %s (%d filas)', $rows > 0 ? '✔' : '·', $table, $rows));
            }

            $this->writeMasterSeeder($newDir, $namespace, $tables, $seeded, $connectionName);
            $this->writeReadme($newDir, $namespace, $connection->getDatabaseName());
        } catch (\Throwable $e) {
            File::deleteDirectory($newDir);

            throw $e;
        }

        File::deleteDirectory($dir);
        if (! File::moveDirectory($newDir, $dir)) {
            $this->error("No se pudo escribir en {$dir}: el volcado está en {$newDir}.");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Generados %d seeders de %d tablas en database/seeders/%s',
            count($seeded),
            count($tables),
            $path,
        ));
        $this->line(sprintf('Restaurar: php artisan db:seed --class="%s\\DatabaseSnapshotSeeder"', $namespace));

        return self::SUCCESS;
    }

    /**
     * Tablas base del esquema actual (pg_tables excluye vistas y foreign tables FDW).
     *
     * @param  list<string>  $excludes
     * @return list<string>
     */
    private function baseTables(Connection $connection, array $excludes): array
    {
        $names = array_column($connection->select(
            'SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename',
        ), 'tablename');

        return array_values(array_diff($names, $excludes));
    }

    /**
     * Orden topológico por dependencias FK (padres primero, ciclos al final).
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function sortByForeignKeys(Connection $connection, array $tables): array
    {
        $edges = $connection->select(<<<'SQL'
            SELECT DISTINCT tc.table_name AS child, ccu.table_name AS parent
            FROM information_schema.table_constraints tc
            JOIN information_schema.constraint_column_usage ccu
              ON ccu.constraint_name = tc.constraint_name
             AND ccu.constraint_schema = tc.constraint_schema
            WHERE tc.constraint_type = 'FOREIGN KEY'
              AND tc.table_schema = current_schema()
            SQL);

        $inSet = array_flip($tables);
        $parents = array_fill_keys($tables, []);
        foreach ($edges as $edge) {
            if ($edge->child !== $edge->parent && isset($inSet[$edge->child], $inSet[$edge->parent])) {
                $parents[$edge->child][$edge->parent] = true;
            }
        }

        $sorted = [];
        $pending = $tables;
        while ($pending !== []) {
            $ready = array_values(array_filter(
                $pending,
                fn (string $t): bool => array_diff_key($parents[$t], array_flip($sorted)) === [],
            ));
            if ($ready === []) {
                $this->warn('Ciclo de FKs detectado en: '.implode(', ', $pending));
                $ready = $pending; // Se insertan tal cual: al restaurar, las FKs se comprueban al final.
            }
            $sorted = array_merge($sorted, $ready);
            $pending = array_values(array_diff($pending, $ready));
        }

        return $sorted;
    }

    /** Vuelca una tabla a un seeder con inserts en chunks. Devuelve filas volcadas. */
    private function dumpTableSeeder(
        Connection $connection,
        string $table,
        string $dir,
        string $namespace,
        int $chunkSize,
        ?string $connectionName,
    ): int {
        $class = Str::studly($table).'TableSeeder';
        $query = $connection->table($table);
        foreach ($this->primaryKeyColumns($connection, $table) as $pkColumn) {
            $query->orderBy($pkColumn);
        }

        $total = 0;
        $chunk = [];
        $handle = null;

        foreach ($query->cursor() as $row) {
            $chunk[] = array_map($this->exportValue(...), (array) $row);
            if (count($chunk) >= $chunkSize) {
                $handle ??= $this->openSeederFile($dir, $namespace, $class);
                $this->writeChunk($handle, $table, $chunk, $connectionName);
                $total += count($chunk);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $handle ??= $this->openSeederFile($dir, $namespace, $class);
            $this->writeChunk($handle, $table, $chunk, $connectionName);
            $total += count($chunk);
        }

        if ($handle !== null) {
            fwrite($handle, "    }\n}\n");
            fclose($handle);
        }

        return $total;
    }

    /** @return list<string> */
    private function primaryKeyColumns(Connection $connection, string $table): array
    {
        return array_column($connection->select(<<<'SQL'
            SELECT kcu.column_name
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON kcu.constraint_name = tc.constraint_name
             AND kcu.constraint_schema = tc.constraint_schema
            WHERE tc.constraint_type = 'PRIMARY KEY'
              AND tc.table_schema = current_schema()
              AND tc.table_name = ?
            ORDER BY kcu.ordinal_position
            SQL, [$table]), 'column_name');
    }

    /** Normaliza valores no portables a PHP (bytea llega como resource). */
    private function exportValue(mixed $value): mixed
    {
        if (is_resource($value)) {
            return '\x'.bin2hex((string) stream_get_contents($value));
        }

        return $value;
    }

    /** @return resource */
    private function openSeederFile(string $dir, string $namespace, string $class)
    {
        $handle = fopen($dir.'/'.$class.'.php', 'wb');
        if ($handle === false) {
            throw new \RuntimeException("No se pudo crear {$class}.php");
        }

        fwrite($handle, <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use Illuminate\Database\Seeder;
            use Illuminate\Support\Facades\DB;

            /** Generado por db:generate-seeders — no editar a mano. */
            class {$class} extends Seeder
            {
                public function run(): void
                {

            PHP);

        return $handle;
    }

    /**
     * @param  resource  $handle
     * @param  list<array<string, mixed>>  $chunk
     */
    private function writeChunk($handle, string $table, array $chunk, ?string $connectionName): void
    {
        // Sin sangrar: añadir espacios al principio de cada línea cambiaría los textos de varias líneas.
        $rows = var_export($chunk, true);

        fwrite($handle, '        DB::connection('.var_export($connectionName, true).")->table('{$table}')->insert({$rows});\n");
    }

    /**
     * @param  list<string>  $tables  Todas las tablas del snapshot, en orden FK.
     * @param  array<string, string>  $seeded  tabla => clase, solo tablas con filas.
     */
    private function writeMasterSeeder(string $dir, string $namespace, array $tables, array $seeded, ?string $connectionName): void
    {
        $connection = var_export($connectionName, true);
        $tableList = implode("\n", array_map(
            fn (string $t): string => "        '{$t}',",
            $tables,
        ));
        $seederMap = implode("\n", array_map(
            fn (string $table): string => "        '{$table}' => {$seeded[$table]}::class,",
            array_keys($seeded),
        ));

        File::put($dir.'/DatabaseSnapshotSeeder.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace};

            use Illuminate\Database\Seeder;
            use Illuminate\Support\Facades\DB;

            /**
             * Restaura el snapshot completo: trunca las tablas, siembra en orden de
             * dependencias FK y resetea las secuencias. Las tablas del snapshot que no
             * existan en la BD destino (p. ej. tablas creadas fuera de migraciones) se
             * omiten con aviso. Generado por db:generate-seeders.
             */
            class DatabaseSnapshotSeeder extends Seeder
            {
                /** Conexión que se volcó; null = la conexión por defecto. */
                private const CONNECTION = {$connection};

                /** Todas las tablas del snapshot, en orden de dependencias FK. */
                private const TABLES = [
            {$tableList}
                ];

                /** Solo las tablas con filas, en el mismo orden. */
                private const SEEDERS = [
            {$seederMap}
                ];

                public function run(): void
                {
                    if (app()->isProduction()) {
                        throw new \RuntimeException('Snapshot seeder deshabilitado en producción.');
                    }

                    \$existing = \$this->existingTables();
                    foreach (array_diff(self::TABLES, \$existing) as \$missing) {
                        \$this->command?->warn("Tabla '{\$missing}' no existe en la BD destino; se omite.");
                    }

                    DB::connection(self::CONNECTION)->transaction(function () use (\$existing): void {
                        \$this->truncateAll(\$existing);
                        \$foreignKeys = \$this->deferForeignKeys();
                        \$this->call(array_values(array_intersect_key(
                            self::SEEDERS,
                            array_flip(\$existing),
                        )));
                        \$this->restoreForeignKeys(\$foreignKeys);
                        \$this->resetSequences();
                    });
                }

                /**
                 * Deja para el final la comprobación de las FKs: una fila puede apuntar a otra que
                 * se inserta después (misma tabla o ciclo entre tablas).
                 *
                 * @return list<object>
                 */
                private function deferForeignKeys(): array
                {
                    \$foreignKeys = DB::connection(self::CONNECTION)->select(<<<'SQL'
                        SELECT t.relname AS table_name, c.conname AS name
                        FROM pg_constraint c
                        JOIN pg_class t ON t.oid = c.conrelid
                        WHERE c.contype = 'f' AND NOT c.condeferrable AND c.conparentid = 0
                          AND t.relnamespace = current_schema()::regnamespace
                        SQL);
                    \$foreignKeys = array_values(array_filter(
                        \$foreignKeys,
                        static fn (object \$key): bool => in_array(\$key->table_name, self::TABLES, true),
                    ));

                    foreach (\$foreignKeys as \$key) {
                        DB::connection(self::CONNECTION)->statement('ALTER TABLE "'.\$key->table_name.'" ALTER CONSTRAINT "'.\$key->name.'" DEFERRABLE INITIALLY DEFERRED');
                    }

                    return \$foreignKeys;
                }

                /** @param list<object> \$foreignKeys */
                private function restoreForeignKeys(array \$foreignKeys): void
                {
                    DB::connection(self::CONNECTION)->statement('SET CONSTRAINTS ALL IMMEDIATE');

                    foreach (\$foreignKeys as \$key) {
                        DB::connection(self::CONNECTION)->statement('ALTER TABLE "'.\$key->table_name.'" ALTER CONSTRAINT "'.\$key->name.'" NOT DEFERRABLE');
                    }
                }

                /** @return list<string> */
                private function existingTables(): array
                {
                    \$names = array_column(DB::connection(self::CONNECTION)->select(
                        'SELECT tablename FROM pg_tables WHERE schemaname = current_schema()',
                    ), 'tablename');

                    return array_values(array_intersect(self::TABLES, \$names));
                }

                /**
                 * Sin CASCADE: vaciaría también las tablas que no están en el snapshot. Si alguna
                 * apunta a estas, PostgreSQL falla y dice cuál.
                 *
                 * @param list<string> \$tables
                 */
                private function truncateAll(array \$tables): void
                {
                    \$quoted = implode(', ', array_map(
                        static fn (string \$table): string => '"'.\$table.'"',
                        \$tables,
                    ));

                    DB::connection(self::CONNECTION)->statement('TRUNCATE TABLE '.\$quoted.' RESTART IDENTITY');
                }

                /** Deja cada secuencia serial/identity apuntando a MAX(col)+1. */
                private function resetSequences(): void
                {
                    \$columns = DB::connection(self::CONNECTION)->select(<<<'SQL'
                        SELECT table_name, column_name
                        FROM information_schema.columns
                        WHERE table_schema = current_schema()
                          AND (column_default LIKE 'nextval(%' OR is_identity = 'YES')
                        SQL);

                    foreach (\$columns as \$column) {
                        if (! in_array(\$column->table_name, self::TABLES, true)) {
                            continue;
                        }

                        DB::connection(self::CONNECTION)->statement(sprintf(
                            'SELECT setval(pg_get_serial_sequence(\'%1\$s\', \'%2\$s\'), (SELECT COALESCE(MAX("%2\$s"), 0) FROM "%1\$s") + 1, false)',
                            \$column->table_name,
                            \$column->column_name,
                        ));
                    }
                }
            }

            PHP);
    }

    private function writeReadme(string $dir, string $namespace, string $database): void
    {
        $date = now()->toDateTimeString();

        File::put($dir.'/README.md', <<<MD
            # Snapshot de datos — {$database}

            Generado el {$date} con `php artisan db:generate-seeders`.
            Un seeder por tabla con datos + `DatabaseSnapshotSeeder` que trunca,
            siembra en orden FK y resetea secuencias. No editar a mano.

            ## Restaurar

            ```bash
            php artisan db:seed --class="{$namespace}\\DatabaseSnapshotSeeder"
            ```

            ## Regenerar

            ```bash
            php artisan db:generate-seeders
            ```
            MD);
    }
}
