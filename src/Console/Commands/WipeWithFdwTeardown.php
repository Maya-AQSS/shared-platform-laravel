<?php

declare(strict_types=1);

namespace Maya\Platform\Console\Commands;

use Illuminate\Database\Console\WipeCommand;
use Maya\Platform\Support\FdwTeardown;

/**
 * `db:wipe` (y `migrate:fresh`, que lo llama) quitando antes las vistas y tablas foráneas.
 *
 * Se hace aquí y no al arrancar el comando porque a este método solo se llega con el permiso
 * dado: un comando cancelado o prohibido no puede haber borrado ya nada.
 *
 * @internal
 */
final class WipeWithFdwTeardown extends WipeCommand
{
    protected function dropAllTables($database)
    {
        FdwTeardown::dropAllInPublicSchema($database);

        parent::dropAllTables($database);
    }
}
