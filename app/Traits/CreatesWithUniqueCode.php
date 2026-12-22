<?php

namespace App\Traits;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// 센터 가입 코드, 트레이너 코드처럼 만들 때 정하는 unique 코드 컬럼이 있는 모델
trait CreatesWithUniqueCode
{
    // 같은 코드가 연달아 부딪힐 일은 거의 없어 몇 번만 다시 만든다 (5자리 코드 3천만 개 중에서 고른다)
    private const MAX_CODE_ATTEMPTS = 5;

    /*
     * $column 에 $generateCode 가 만든 코드를 넣어 행을 만든다.
     * 생성 함수는 이미 있는 코드를 피하지만, 동시 요청이 같은 코드를 고르면 뒤 insert 가 unique 제약에 걸린다.
     * 그때 500 으로 끝내지 않고 새 코드로 다시 만든다. 부딪힌 insert 만 되돌리게 savepoint(중첩 트랜잭션) 안에서 만든다
     */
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

    /*
     * 이 모델 표의 $column unique 제약에 걸린 위반인지. MySQL 은 인덱스 이름, SQLite 는 표.컬럼으로 알려 준다.
     * 코드를 다시 만들 때는 다른 컬럼(이메일 등)에 걸린 것을 거르고, 대표 가입은 이메일 중복만 골라 잡는 데 쓴다
     */
    public static function isUniqueViolationOf(UniqueConstraintViolationException $exception, string $column): bool
    {
        $table = (new static())->getTable();

        return Str::contains($exception->getMessage(), ["{$table}_{$column}_unique", "{$table}.{$column}"]);
    }
}
