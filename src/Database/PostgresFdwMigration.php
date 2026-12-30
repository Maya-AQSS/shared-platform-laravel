<?php

namespace Maya\Platform\Database;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Utilidades compartidas entre migraciones que montan catálogo vía postgres_fdw.
 *
 * Los nombres de relación pasados como identificadores deben ser valores controlados
 * por la migración (constantes), no entrada de usuario.
 */
final class PostgresFdwMigration
{
    /**
     * Activa postgres_fdw. Siempre devuelve true: si no se puede, lanza.
     *
     * Una migración que siguiera sin la extensión quedaría como aplicada con su transacción
     * deshecha por PostgreSQL, y Laravel no volvería a ejecutarla.
     *
     * @throws RuntimeException si el usuario de la migración no puede crear la extensión
     */
    public static function ensurePostgresFdwExtension(?string $catalogLabel = null): bool
    {
        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS postgres_fdw');
        } catch (Throwable $e) {
            $suffix = $catalogLabel !== null && $catalogLabel !== '' ? " ({$catalogLabel})" : '';

            throw new RuntimeException(
                "Cannot activate postgres_fdw{$suffix}: a superuser has to run CREATE EXTENSION postgres_fdw in this database",
                previous: $e,
            );
        }

        return true;
    }

    /**
     * Crea servidor FDW y user mapping para CURRENT_USER (patrón users / teams), y los pone al día
     * con la configuración si ya existían: así una contraseña o un host nuevos llegan al migrar.
     *
     * Solo el dueño del servidor puede cambiarlo. Si lo creó otro usuario (p. ej. el privilegiado
     * de ensure-slot-resources.sh), servidor y mapping se dejan como están y se avisa si difieren.
     *
     * No usa `password_required 'false'`: en PostgreSQL solo un superusuario puede crear o modificar
     * mappings con esa opción; las migraciones suelen ejecutarse con el usuario de aplicación (p. ej. Docker).
     */
    public static function createFdwServerWithUserMapping(
        string $serverName,
        string $host,
        string $port,
        string $database,
        string $username,
        #[SensitiveParameter] string $password,
    ): void {
        $server = ['host' => $host, 'port' => $port, 'dbname' => $database];
        $mapping = ['user' => $username, 'password' => $password];

        DB::statement(
            "CREATE SERVER IF NOT EXISTS {$serverName} FOREIGN DATA WRAPPER postgres_fdw OPTIONS (".self::optionsSql($server).')'
        );
        self::userMappingStatement(
            $serverName,
            "CREATE USER MAPPING IF NOT EXISTS FOR CURRENT_USER SERVER {$serverName} OPTIONS (".self::optionsSql($mapping).')',
        );

        $current = DB::selectOne("
            SELECT pg_has_role(s.srvowner, 'USAGE') AS owned,
                   (SELECT json_object_agg(option_name, option_value) FROM pg_options_to_table(s.srvoptions)) AS server,
                   (SELECT json_object_agg(option_name, option_value) FROM pg_options_to_table(m.umoptions)) AS mapping
              FROM pg_foreign_server s
              LEFT JOIN pg_user_mappings m ON m.srvid = s.oid AND m.usename = current_user
             WHERE s.srvname = ?
        ", [$serverName]);

        if ($current === null) {
            return; // migrate --pretend
        }

        $currentServer = json_decode($current->server ?? '{}', true);
        $currentMapping = json_decode($current->mapping ?? '{}', true);
        $serverChanges = array_diff_assoc($server, $currentServer);
        $mappingChanges = array_diff_assoc($mapping, $currentMapping);

        if (! $current->owned) {
            if ($serverChanges !== [] || $mappingChanges !== []) {
                logger()->warning("FDW: {$serverName} belongs to another role and was left as it is, but it does not match the configuration", [
                    'options' => array_keys($serverChanges + $mappingChanges),
                ]);
            }

            return;
        }

        if ($serverChanges !== []) {
            DB::statement("ALTER SERVER {$serverName} OPTIONS (".self::optionsSql($serverChanges, $currentServer).')');
        }

        if ($mappingChanges !== []) {
            self::userMappingStatement(
                $serverName,
                "ALTER USER MAPPING FOR CURRENT_USER SERVER {$serverName} OPTIONS (".self::optionsSql($mappingChanges, $currentMapping).')',
            );
        }
    }

    /**
     * Opciones de un CREATE, o de un ALTER si se dan las actuales (SET las que existen, ADD las que no).
     *
     * @param  array<string, string>  $options
     * @param  array<string, string>|null  $current
     */
    private static function optionsSql(array $options, ?array $current = null): string
    {
        $parts = [];

        foreach ($options as $name => $value) {
            $action = match (true) {
                $current === null => '',
                isset($current[$name]) => 'SET ',
                default => 'ADD ',
            };
            $parts[] = $action.$name." '".self::escapeSqlLiteral($value)."'";
        }

        return implode(', ', $parts);
    }

    /**
     * El SQL lleva la contraseña y la QueryException lo incluye en su mensaje: no se encadena, para
     * que no acabe en los logs.
     */
    private static function userMappingStatement(string $serverName, #[SensitiveParameter] string $sql): void
    {
        try {
            DB::statement($sql);
        } catch (Throwable $e) {
            throw new RuntimeException(sprintf(
                'Cannot create or update the user mapping of %s (SQLSTATE %s). The SQL is omitted because it contains the password.',
                $serverName,
                $e->getCode(),
            ));
        }
    }

    /**
     * Elimina user mapping y servidor FDW (no borra la extensión postgres_fdw).
     */
    public static function dropFdwServerAndUserMapping(string $serverName): void
    {
        DB::statement('DROP USER MAPPING IF EXISTS FOR CURRENT_USER SERVER '.$serverName);
        DB::statement('DROP SERVER IF EXISTS '.$serverName.' CASCADE');
    }

    /**
     * Escapa literales interpolados en OPTIONS (schema_name, table_name, etc.).
     */
    public static function escapeSqlLiteral(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    /**
     * Elimina una vista o tabla base en `public` sin abortar si el tipo no coincide.
     */
    public static function dropViewOrTableInPublic(string $relationName): void
    {
        $safeName = self::escapeSqlLiteral($relationName);

        DB::statement("
            DO \$\$ BEGIN
                IF EXISTS (
                    SELECT 1
                    FROM information_schema.views
                    WHERE table_schema = 'public'
                      AND table_name = '{$safeName}'
                ) THEN
                    EXECUTE 'DROP VIEW ' || quote_ident('{$safeName}');
                ELSIF EXISTS (
                    SELECT 1
                    FROM information_schema.tables
                    WHERE table_schema = 'public'
                      AND table_name = '{$safeName}'
                      AND table_type = 'BASE TABLE'
                ) THEN
                    EXECUTE 'DROP TABLE ' || quote_ident('{$safeName}');
                END IF;
            END \$\$
        ");
    }

    public static function dropForeignTableIfExists(string $fdwTableName): void
    {
        DB::statement('DROP FOREIGN TABLE IF EXISTS '.$fdwTableName.' CASCADE');
    }

    /**
     * Crea `{base}_fdw` apuntando a `remoteSchema.remoteRelation` y una vista `{base}` con SELECT directo.
     */
    public static function createForeignTableWithPassThroughView(
        string $catalogBaseName,
        string $foreignColumnsSql,
        string $viewSelectSql,
        string $fdwServer,
        string $remoteSchema,
        string $remoteRelationName,
    ): void {
        $fdwTable = $catalogBaseName.'_fdw';
        $safeSchema = self::escapeSqlLiteral($remoteSchema);
        $safeRelation = self::escapeSqlLiteral($remoteRelationName);

        DB::statement('
            CREATE FOREIGN TABLE IF NOT EXISTS '.$fdwTable.' (
                '.$foreignColumnsSql.'
            )
            SERVER '.$fdwServer.'
            OPTIONS (schema_name \''.$safeSchema.'\', table_name \''.$safeRelation.'\')
        ');

        DB::statement('
            CREATE OR REPLACE VIEW '.$catalogBaseName.' AS
            SELECT '.$viewSelectSql.'
            FROM '.$fdwTable.'
        ');

        self::revokeAppUserWriteOnFdwRelation($fdwTable);
    }

    /**
     * Fuerza solo lectura sobre la foreign table para el usuario de aplicación de PostgreSQL.
     */
    public static function revokeAppUserWriteOnFdwRelation(string $fdwTableName): void
    {
        $appUser = config('database.connections.pgsql.username');

        if ($appUser === null || $appUser === '') {
            return;
        }

        try {
            // Con savepoint: PostgreSQL deshace entera la transacción de la migración en cuanto falla
            // una sentencia, aunque aquí se capture el error.
            DB::transaction(static function () use ($fdwTableName, $appUser): void {
                DB::statement('REVOKE INSERT, UPDATE, DELETE ON '.$fdwTableName.' FROM "'.$appUser.'"');
                DB::statement('GRANT SELECT ON '.$fdwTableName.' TO "'.$appUser.'"');
            });

            // PostgreSQL no falla si el permiso le llega por otro lado: un grupo, PUBLIC o ser superusuario.
            $canStillWrite = DB::selectOne(
                "SELECT has_table_privilege(?, ?, 'INSERT, UPDATE, DELETE') AS allowed",
                [$appUser, $fdwTableName],
            )?->allowed;
            if ($canStillWrite === true) {
                logger()->warning("FDW: {$appUser} can still write to {$fdwTableName} after the REVOKE");
            }
        } catch (Throwable $e) {
            logger()->warning("FDW: could not set permissions for {$appUser} on {$fdwTableName}: {$e->getMessage()}");
        }
    }
}
