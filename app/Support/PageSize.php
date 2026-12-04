<?php

namespace App\Support;

class PageSize
{
    public const OPTIONS = [25, 50, 100, 200, 500];
    public const DEFAULT = 50;
    public const MAX = 500;

    public static function resolve(int $default = self::DEFAULT): int
    {
        $value = request()->query('per_page', $default);
        if (! is_scalar($value) || ! preg_match('/^[1-9][0-9]*$/', (string) $value)) {
            return $default;
        }
        return min(self::MAX, (int) $value);
    }
}
