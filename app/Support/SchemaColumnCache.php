<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SchemaColumnCache
{
    public function hasTable(string $table): bool
    {
        $request = app(Request::class);
        $cacheKey = self::class.'.table.'.$table;

        if (!$request->attributes->has($cacheKey)) {
            $request->attributes->set($cacheKey, Schema::hasTable($table));
        }

        return $request->attributes->get($cacheKey);
    }

    public function columns(string $table): ?array
    {
        $request = app(Request::class);
        $cacheKey = self::class.'.columns.'.$table;

        if (! $request->attributes->has($cacheKey)) {
            $columns = $this->hasTable($table) ? array_column($this->metadata($table), 'name') : null;
            $request->attributes->set($cacheKey, $columns);
        }

        $columns = $request->attributes->get($cacheKey);

        return is_array($columns) ? $columns : null;
    }

    public function hasColumn(string $table, string $column): bool
    {
        return in_array($column, $this->columns($table) ?? [], true);
    }

    public function columnType(string $table, string $column): string
    {
        $request = app(Request::class);
        $cacheKey = self::class.'.type.'.$table.'.'.$column;
        if (!$request->attributes->has($cacheKey)) {
            $request->attributes->set($cacheKey, $this->resolveColumnType($table, $column));
        }

        return $request->attributes->get($cacheKey);
    }

    public function filterPayload(string $table, array $payload): array
    {
        $columns = $this->columns($table);
        if ($columns === null) {
            return $payload;
        }

        return array_intersect_key($payload, array_fill_keys($columns, true));
    }

    private function metadata(string $table): array
    {
        $request = app(Request::class);
        $cacheKey = self::class.'.metadata.'.$table;

        if (!$request->attributes->has($cacheKey)) {
            $request->attributes->set($cacheKey, Schema::getColumns($table));
        }

        return $request->attributes->get($cacheKey);
    }

    private function resolveColumnType(string $table, string $column): string
    {
        if (!Schema::getConnection()->usingNativeSchemaOperations()) {
            return Schema::getColumnType($table, $column);
        }

        foreach ($this->metadata($table) as $metadata) {
            if (strtolower($metadata['name']) === $column) {
                return $metadata['type_name'];
            }
        }

        throw new InvalidArgumentException("There is no column with name '$column' on table '$table'.");
    }
}
