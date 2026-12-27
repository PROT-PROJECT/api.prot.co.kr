<?php

namespace Tests\Feature;

use App\Models\ConversationReport;
use App\Models\Holiday;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 개발 수정 요청서 29쪽: 일반 신고는 영업일 기준 24시간 안에 처음 확인한다
 */
class ReportFirstCheckDueTest extends BaseTestCase
{
    public function test_due_skips_weekends_and_holidays(): void
    {
        $due = fn (string $at) => ConversationReport::getFirstCheckDueAt(Carbon::parse($at))->format('Y-m-d H:i');

        Holiday::query()->create(['date' => '2027-01-01', 'name' => '신정']);

        $this->assertSame('2026-12-29 15:00', $due('2026-12-28 15:00'));
        // 목요일 접수, 금요일은 공휴일, 주말을 건너 월요일
        $this->assertSame('2027-01-04 15:00', $due('2026-12-31 15:00'));
        // 토요일 접수는 월요일 0시부터
        $this->assertSame('2027-01-05 00:00', $due('2027-01-02 09:00'));
    }
}
