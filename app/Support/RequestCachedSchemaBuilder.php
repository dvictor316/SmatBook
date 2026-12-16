<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Http\Request;

/**
 * Reuses read-only schema metadata during one HTTP request.
 *
 * Laravel's hasColumn() and hasTable() methods query the database catalog.
 * Keeping the underlying metadata in request attributes avoids repeating those
 * catalog queries while preserving fresh schema checks on the next request.
 */
class RequestCachedSchemaBuilder extends Builder
{
    public function __construct(Connection $connection)
    {
        parent::__construct($connection);
    }

    public function getTables()
    {
        return $this->rememberMetadata(__FUNCTION__, [], fn () => parent::getTables());
    }

    public function getViews()
    {
        return $this->rememberMetadata(__FUNCTION__, [], fn () => parent::getViews());
    }

    public function getColumns($table)
    {
        return $this->rememberMetadata(__FUNCTION__, [$table], fn () => parent::getColumns($table));
    }

    public function getIndexes($table)
    {
        return $this->rememberMetadata(__FUNCTION__, [$table], fn () => parent::getIndexes($table));
    }

    public function getForeignKeys($table)
    {
        return $this->rememberMetadata(__FUNCTION__, [$table], fn () => parent::getForeignKeys($table));
    }

    private function rememberMetadata(string $method, array $arguments, Closure $callback): array
    {
        if (app()->runningInConsole() || ! app()->bound('request')) {
            return $callback();
        }

        $request = app('request');
        if (! $request instanceof Request) {
            return $callback();
        }

        $key = self::class.'.'.$this->connection->getName().'.'.$method.'.'.sha1(serialize($arguments));
        if ($request->attributes->has($key)) {
            return $request->attributes->get($key);
        }

        $metadata = $callback();
        $request->attributes->set($key, $metadata);

        return $metadata;
    }
}
