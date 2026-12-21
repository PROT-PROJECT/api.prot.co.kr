<?php

namespace App\Traits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesWithUniqueCode
{
    private const MAX_CODE_ATTEMPTS = 5;

    protected static function createWithUniqueCode(string $column, callable $generateCode, array $attributes): static
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => static::query()->create([...$attributes, $column => $generateCode()]));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::MAX_CODE_ATTEMPTS || !static::isUniqueViolationOf($exception, $column)) {
                    throw $exception;
                }
            }
        }
    }

    public static function isUniqueViolationOf(UniqueConstraintViolationException $exception, string $column): bool
    {
        $table = (new static())->getTable();

        return Str::contains($exception->getMessage(), ["{$table}_{$column}_unique", "{$table}.{$column}"]);
    }
}
