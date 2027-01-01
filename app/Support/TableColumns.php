<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

final class TableColumns
{
    /** @var array<string, true> */
    private static array $known = [];

    /**
     * Schema::hasColumn() without querying information_schema on every call.
     * Only positive answers are remembered, so a column added later is still noticed.
     */
    public static function has(string $table, string $column): bool
    {
        $connection = Schema::getConnection();
        $key = $connection->getName().'|'.$connection->getDatabaseName().'|'.$table.'|'.$column;

        if (isset(self::$known[$key])) {
            return true;
        }

        if (! Schema::hasColumn($table, $column)) {
            return false;
        }

        return self::$known[$key] = true;
    }
}
