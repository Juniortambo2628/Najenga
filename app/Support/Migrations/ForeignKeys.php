<?php

namespace App\Support\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Foreign key columns that match the column they point at.
 *
 * Najenga's production tables predate Laravel's defaults: some ids are
 * `int unsigned`, not `bigint unsigned` (see align_fk_column_types). MySQL
 * refuses a foreign key between two different integer types (errno 150,
 * "Foreign key constraint is incorrectly formed"), so `foreignId()` can't be
 * used against an existing table. This reads the referenced column's type and
 * makes the new column the same.
 */
final class ForeignKeys
{
    /** @var array<string, string> referenced "table.column" => its column type */
    private static array $types = [];

    /**
     * Add an integer column typed like `$refTable.$refColumn`. Chain
     * ->nullable() etc. on it, then add the constraint with constrain().
     */
    public static function column(Blueprint $table, string $column, string $refTable, string $refColumn = 'id'): ColumnDefinition
    {
        [$method, $unsigned] = self::integerType($refTable, $refColumn);

        return $table->{$method}($column, false, $unsigned);
    }

    /**
     * The foreign key itself.
     *
     * @param  'cascade'|'null'|'restrict'  $onDelete
     */
    public static function constrain(Blueprint $table, string $column, string $refTable, string $onDelete = 'cascade', string $refColumn = 'id'): void
    {
        $foreign = $table->foreign($column)->references($refColumn)->on($refTable);
        match ($onDelete) {
            'cascade' => $foreign->cascadeOnDelete(),
            'null' => $foreign->nullOnDelete(),
            default => $foreign->restrictOnDelete(),
        };
    }

    /**
     * Make an existing column match the column it points at (MySQL only),
     * keeping whether it may be null. For a column a failed run left behind.
     */
    public static function align(string $table, string $column, string $refTable, string $refColumn = 'id'): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $type = self::type($refTable, $refColumn);
        $nullable = DB::selectOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$table, $column],
        )?->IS_NULLABLE === 'YES';
        if ($type) {
            DB::statement(sprintf('ALTER TABLE `%s` MODIFY `%s` %s %s', $table, $column, $type, $nullable ? 'NULL' : 'NOT NULL'));
        }
    }

    /** Whether a foreign key already exists on the column. */
    public static function exists(string $table, string $column): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return collect(Schema::getForeignKeys($table))->contains(fn ($fk) => $fk['columns'] === [$column]);
        }

        return DB::selectOne(
            'SELECT 1 AS found FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column],
        ) !== null;
    }

    /** @return array{0: string, 1: bool} the Blueprint method and whether it's unsigned */
    private static function integerType(string $refTable, string $refColumn): array
    {
        $type = strtolower(self::type($refTable, $refColumn) ?? 'bigint unsigned');
        $unsigned = str_contains($type, 'unsigned');

        $method = match (true) {
            str_starts_with($type, 'bigint') => 'bigInteger',
            str_starts_with($type, 'mediumint') => 'mediumInteger',
            str_starts_with($type, 'smallint') => 'smallInteger',
            str_starts_with($type, 'tinyint') => 'tinyInteger',
            default => 'integer',
        };

        return [$method, $unsigned];
    }

    /** The referenced column's MySQL type ("int(10) unsigned"), or null off MySQL. */
    private static function type(string $refTable, string $refColumn): ?string
    {
        if (DB::getDriverName() !== 'mysql') {
            return null;
        }

        return self::$types["{$refTable}.{$refColumn}"] ??= DB::selectOne(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$refTable, $refColumn],
        )?->COLUMN_TYPE;
    }
}
