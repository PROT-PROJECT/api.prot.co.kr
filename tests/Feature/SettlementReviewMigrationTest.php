<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\BaseTestCase;

class SettlementReviewMigrationTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_이의가_있으면_되돌리지_않고_없으면_대표_ID_필수_조건까지_되돌린다()
    {
        $migration = require database_path('migrations/2027_01_16_200000_add_trainer_settlement_review.php');
        DB::table('settlement_holds')->insert(['lesson_id' => 1, 'reason' => '지급률 확인', 'trainer_id' => 1]);

        $message = null;
        try {
            $migration->down();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        $this->assertSame('트레이너 이의가 있는 동안에는 되돌릴 수 없습니다.', $message);
        $this->assertTrue(Schema::hasTable('settlement_confirmations'));

        DB::table('settlement_holds')->delete();
        $migration->down();

        $this->assertFalse(Schema::hasColumn('settlement_holds', 'trainer_id'));
        $this->assertFalse(collect(Schema::getColumns('settlement_holds'))->firstWhere('name', 'owner_id')['nullable']);
    }
}
