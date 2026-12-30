<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Base de datos y rol sin privilegios propios de la prueba, en el PostgreSQL de TEST_PG_HOST
 * (con TEST_PG_PORT, TEST_PG_USERNAME y TEST_PG_PASSWORD, de un superusuario). Sin esa variable,
 * la prueba se salta.
 */
trait UsesPostgres
{
    protected string $pgDatabase;

    protected string $pgAppRole;

    public function setUpPostgres(): void
    {
        if (getenv('TEST_PG_HOST') === false) {
            $this->markTestSkipped('Necesita PostgreSQL: define TEST_PG_HOST.');
        }

        $id = bin2hex(random_bytes(4));
        $this->pgDatabase = "l13_test_{$id}";
        $this->pgAppRole = "l13_app_{$id}";

        $this->definePgConnection('pg_admin', 'postgres');
        DB::connection('pg_admin')->statement("CREATE DATABASE {$this->pgDatabase}");
        DB::connection('pg_admin')->statement("CREATE ROLE {$this->pgAppRole} LOGIN PASSWORD 'app'");

        $this->definePgConnection('pgsql', $this->pgDatabase);
        $this->definePgConnection('pgsql_app', $this->pgDatabase, $this->pgAppRole, 'app');
        config(['database.default' => 'pgsql']);

        $this->beforeApplicationDestroyed(function (): void {
            DB::purge('pgsql');
            DB::purge('pgsql_app');
            DB::connection('pg_admin')->statement("DROP DATABASE {$this->pgDatabase} WITH (FORCE)");
            DB::connection('pg_admin')->statement("DROP ROLE {$this->pgAppRole}");
            DB::purge('pg_admin');
        });
    }

    /** La app: dueña de `public` y con USAGE sobre postgres_fdw, como en los despliegues. */
    public function usePgAppRole(): void
    {
        DB::unprepared("
            CREATE EXTENSION IF NOT EXISTS postgres_fdw;
            GRANT USAGE ON FOREIGN DATA WRAPPER postgres_fdw TO {$this->pgAppRole};
            ALTER SCHEMA public OWNER TO {$this->pgAppRole};
        ");
        config(['database.default' => 'pgsql_app']);
    }

    private function definePgConnection(string $name, string $database, ?string $username = null, ?string $password = null): void
    {
        config(["database.connections.{$name}" => [
            'driver' => 'pgsql',
            'host' => getenv('TEST_PG_HOST'),
            'port' => getenv('TEST_PG_PORT') ?: '5432',
            'database' => $database,
            'username' => $username ?? (getenv('TEST_PG_USERNAME') ?: 'postgres'),
            'password' => $password ?? (getenv('TEST_PG_PASSWORD') ?: ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]]);
    }
}
