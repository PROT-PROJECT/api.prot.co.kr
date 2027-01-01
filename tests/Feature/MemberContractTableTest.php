<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// 계약서 전자서명은 Spring 이 처리한다. 여기서는 표의 제약만 본다
class MemberContractTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_template_version_is_unique_per_type(): void
    {
        $row = ['type' => 'PT', 'version' => '1.0', 'title' => '시험 양식', 'body' => '시험 본문'];

        DB::table('contract_templates')->insert($row);
        DB::table('contract_templates')->insert(['type' => 'MEMBERSHIP'] + $row);

        $this->expectException(QueryException::class);
        DB::table('contract_templates')->insert($row);
    }
}
