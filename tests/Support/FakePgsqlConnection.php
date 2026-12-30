<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

/** Conexión que dice ser pgsql, con una tabla foránea y una vista, y solo apunta lo que se le manda. */
final class FakePgsqlConnection extends SQLiteConnection
{
    /** @var list<string> */
    public array $statements = [];

    public static function register(string $name): void
    {
        DB::extend('fake_pgsql', static fn (): self => new self(new \PDO('sqlite::memory:'), ':memory:'));
        config(["database.connections.{$name}" => ['driver' => 'fake_pgsql']]);
    }

    public function getDriverName(): string
    {
        return 'pgsql';
    }

    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
    {
        return match (true) {
            str_contains($query, 'information_schema.foreign_tables') => [(object) ['name' => 'users_fdw']],
            str_contains($query, 'information_schema.views') => [(object) ['name' => 'teams']],
            default => [],
        };
    }

    public function statement($query, $bindings = []): bool
    {
        $this->statements[] = $query;

        return true;
    }

    /** @return list<string> */
    public function drops(): array
    {
        return array_values(array_filter($this->statements, static fn (string $sql): bool => str_starts_with($sql, 'DROP')));
    }
}
