<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;

/*
 * 마이그레이션이 운영 DB(MySQL)에서도 돌 수 있는지. 테스트 DB 는 SQLite 라 MySQL 에서만 걸리는 제한을 이름 길이로 따로 본다
 */
class MigrationsTest extends BaseTestCase
{
    // MySQL 은 인덱스 이름이 64자를 넘으면 마이그레이션이 실패한다 (SQLite 는 막지 않는다). 자동으로 지은 이름이 길면 이름을 직접 준다
    const MYSQL_IDENTIFIER_MAX_LENGTH = 64;

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인덱스_이름은_MySQL_길이_제한_안이다()
    {
        $indexNames = collect(DB::select("select name from sqlite_master where type = 'index' and name not like 'sqlite_%'"))->pluck('name');

        $this->assertNotEmpty($indexNames);
        $this->assertEquals([], $indexNames->filter(fn (string $name) => mb_strlen($name) > self::MYSQL_IDENTIFIER_MAX_LENGTH)->values()->all());
    }
}
