<?php

namespace Tey\Concierge\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the indexes Concierge's migrations give its foreign keys. Migrations published into apps call it, so its name and signature stay.
 */
final class ForeignKeyIndexes
{
    /**
     * Index each column as <table>_<column>_index, skipping a missing table or column and a column an index already leads with, as MySQL's
     * own foreign key indexes and the starter kit's matching migration do. Expression indexes lead with no column.
     *
     * @param  array<string, list<string>>  $keys  columns by table
     */
    public static function add(array $keys): void
    {
        foreach ($keys as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $leading = array_map(fn (array $index) => $index['columns'][0] ?? null, Schema::getIndexes($table));
            $missing = array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column) && ! in_array($column, $leading, true));

            if ($missing !== []) {
                Schema::table($table, function (Blueprint $blueprint) use ($table, $missing) {
                    foreach ($missing as $column) {
                        $blueprint->index($column, "{$table}_{$column}_index");
                    }
                });
            }
        }
    }
}
