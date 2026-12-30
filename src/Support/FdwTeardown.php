<?php

declare(strict_types=1);

namespace Maya\Platform\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Elimina las vistas y foreign tables (postgres_fdw) del schema `public` antes
 * de un `migrate:fresh` / `db:wipe`.
 *
 * `db:wipe` solo dropea tablas base: deja atrás las vistas pass-through y las
 * foreign tables que crea el paquete shared-profile (`users`, `teams`,
 * `study_types`, …). En la siguiente corrida de migraciones, las migraciones
 * que recrean esas vistas con `CREATE OR REPLACE VIEW` (p.ej. el rewrite de
 * `teams`) fallan con «cannot drop columns from view» porque la vista vieja
 * sigue existiendo. Limpiarlas aquí deja `migrate:fresh` reproducible.
 *
 * En entorno de testing las entidades FDW son tablas físicas (no vistas ni
 * foreign tables), así que este teardown no encuentra nada y es inofensivo.
 */
final class FdwTeardown
{
    public static function dropAllInPublicSchema(?string $connection = null): void
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        // Foreign tables primero (CASCADE arrastra las vistas que dependen de
        // ellas); luego cualquier vista restante.
        foreach (self::names($db, 'foreign_tables', 'foreign_table_schema', 'foreign_table_name') as $name) {
            $db->statement('DROP FOREIGN TABLE IF EXISTS "'.$name.'" CASCADE');
        }

        foreach (self::names($db, 'views', 'table_schema', 'table_name') as $name) {
            $db->statement('DROP VIEW IF EXISTS "'.$name.'" CASCADE');
        }
    }

    /**
     * Relaciones de `public`, salvo las de una extensión: PostgreSQL no deja borrarlas por
     * separado (p. ej. las vistas de pg_stat_statements).
     *
     * @return list<string>
     */
    private static function names(Connection $db, string $catalog, string $schemaColumn, string $nameColumn): array
    {
        return array_column($db->select("
            SELECT r.{$nameColumn} AS name
              FROM information_schema.{$catalog} r
             WHERE r.{$schemaColumn} = 'public'
               AND NOT EXISTS (
                   SELECT 1 FROM pg_depend d
                    WHERE d.classid = 'pg_class'::regclass
                      AND d.deptype = 'e'
                      AND d.objid = format('%I.%I', r.{$schemaColumn}, r.{$nameColumn})::regclass
               )
        "), 'name');
    }
}
