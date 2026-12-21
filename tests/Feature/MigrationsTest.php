<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;

class MigrationsTest extends BaseTestCase
{
    const MYSQL_IDENTIFIER_MAX_LENGTH = 64;

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인덱스_이름은_MySQL_길이_제한_안이다()
    {
        $indexNames = collect(DB::select("select name from sqlite_master where type = 'index' and name not like 'sqlite_%'"))->pluck('name');

        $this->assertNotEmpty($indexNames);
        $this->assertEquals([], $indexNames->filter(fn (string $name) => mb_strlen($name) > self::MYSQL_IDENTIFIER_MAX_LENGTH)->values()->all());
    }
}
