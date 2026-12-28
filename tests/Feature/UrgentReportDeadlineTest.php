<?php

namespace Tests\Feature;

use App\Models\ConversationReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UrgentReportDeadlineTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function 긴급_신고는_운영시간_1시간_안에_확인한다()
    {
        $due = fn (string $at) => ConversationReport::getFirstCheckDueAt(Carbon::parse($at), 'SEXUAL')->format('Y-m-d H:i');

        // 2027-01-08 은 금요일
        $this->assertSame('2027-01-08 11:00', $due('2027-01-08 10:00'));
        $this->assertSame('2027-01-08 10:00', $due('2027-01-08 07:00'));
        $this->assertSame('2027-01-11 09:30', $due('2027-01-08 21:30'));
        $this->assertSame('2027-01-11 10:00', $due('2027-01-09 15:00'));
    }
}
