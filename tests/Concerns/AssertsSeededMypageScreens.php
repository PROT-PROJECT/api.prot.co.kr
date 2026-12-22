<?php

namespace Tests\Concerns;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\PtProductType;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Trainer;
use App\Models\User;
use Database\Seeders\TestSeeder;

/*
 * TestSeeder 가 만든 16 마이와 탈퇴 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 요일, 자정 직후)가 같이 쓴다.
 * 출석한 날은 돌린 날 기준이고, 이지훈 지난 이용권의 횟수는 이번 주 이지원 무료 체험이 돌린 시각에 끝났는지에 따라 달라 같은 단언으로 확인한다
 */
trait AssertsSeededMypageScreens
{
    private function getSeededMypageCenterUser(): CenterUser
    {
        return CenterUser::query()->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)->where('name', '이지훈')->sole();
    }

    /*
     * 회원 이지훈 마이 (마이_회원): "12일 연속", "총 출석 68", "총 PT 42". 오늘은 출석하지 않아 어제부터 센다.
     * 출석은 가입일과 회원권 시작일 뒤이고, 13일 전과 한 달 전 같은 날(03 대시보드 일일 앱 출석의 비교 날)은 비어 있다.
     * 마이 값을 맞추려고 더한 출석은 그날 수업 전에 입장한다 (04 체크인 화면의 1 ~ 7일 전 출석은 Figma 시각 그대로다)
     */
    protected function assertLeeJihoonMypage(): void
    {
        $leeJihoon = $this->getSeededMypageCenterUser();

        $this->actingAs(User::query()->findOrFail($leeJihoon->user_id))
            ->json('get', '/api/mypage')
            ->assertStatus(200)
            ->assertJsonPath('data', [
                'check_in_count' => TestSeeder::LEE_JIHOON_CHECK_IN_COUNT,
                'completed_lesson_count' => TestSeeder::LEE_JIHOON_COMPLETED_LESSON_COUNT,
            ]);

        $checkedInOns = $leeJihoon->checkIns()->orderByDesc('checked_in_on')->pluck('checked_in_on');
        $this->assertEquals(collect(TestSeeder::getLeeJihoonCheckInDaysAgo())->map(fn (int $daysAgo) => today()->subDays($daysAgo)->toDateString())->all(), $checkedInOns->all());

        foreach ([today(), today()->subDays(13), today()->subMonthNoOverflow()] as $emptyDay) {
            $this->assertNotContains($emptyDay->toDateString(), $checkedInOns);
        }
        $this->assertTrue($checkedInOns->last() >= max($leeJihoon->joined_on, $leeJihoon->currentMembership->started_on), $checkedInOns->last());

        // 마이 값을 맞추려고 더한 출석(8일 전부터)은 그날 수업이 시작하기 전에 입장하고 수업이 끝난 뒤 퇴장했다. 그런 날이 있다
        $lessonsByDay = $leeJihoon->lessons()->where('status', '!=', LessonStatus::CANCELED)->get()->groupBy(fn ($lesson) => substr($lesson->scheduled_started_at, 0, 10));
        $addedCheckIns = $leeJihoon->checkIns()->where('checked_in_on', '<=', today()->subDays(8)->toDateString())->get();
        $lessonDayCheckIns = $addedCheckIns->filter(fn ($checkIn) => $lessonsByDay->has($checkIn->checked_in_on));

        $this->assertNotEmpty($lessonDayCheckIns);
        foreach ($lessonDayCheckIns as $checkIn) {
            foreach ($lessonsByDay[$checkIn->checked_in_on] as $lesson) {
                $startedAt = min($lesson->scheduled_started_at, $lesson->started_at ?? $lesson->scheduled_started_at);
                $endedAt = max($lesson->scheduled_ended_at, $lesson->ended_at ?? $lesson->scheduled_ended_at);

                $this->assertTrue($checkIn->checked_in_at < $startedAt && $checkIn->checked_out_at > $endedAt, "{$checkIn->checked_in_at} ~ {$checkIn->checked_out_at}, 수업 {$startedAt} ~ {$endedAt}");
            }
        }
    }

    /*
     * 이지훈의 지난 PT 이용권 (총 PT 42 를 채운다). 지금 퇴사한 트레이너와 횟수를 모두 마쳐 끝났고, 03 대시보드 PT 등록 건수에 들지 않게 지난달 1일보다 앞에 샀다.
     * 수업은 이지훈의 다른 수업보다 앞에 끝났고, 퇴사한 트레이너라 회원앱 등록한 트레이너에 나오지 않으며, 대표 숫자 카드 재등록률이 바뀌지 않는다.
     * 김민수와 완료한 수업은 늘지 않는다 (회원 상세 "11번째" 는 AssertsSeededUserScreens 가 본다)
     */
    protected function assertLeeJihoonPastPtTicket(): void
    {
        $leeJihoon = $this->getSeededMypageCenterUser();
        $pastTrainer = Trainer::query()->where('name', TestSeeder::LEE_JIHOON_PAST_TRAINER)->sole();
        $pastTicket = $leeJihoon->ptTickets()->where('trainer_id', $pastTrainer->id)->sole();

        $this->assertEquals(CenterTrainerStatus::RESIGNED, CenterTrainer::query()->where('center_id', $leeJihoon->center_id)->where('trainer_id', $pastTrainer->id)->sole()->status);
        $this->assertEquals([0, $pastTicket->lesson_count], [$pastTicket->getRemainingCount(), $pastTicket->lessons()->where('status', LessonStatus::COMPLETED)->count()]);
        $this->assertTrue($pastTicket->created_at->lt(today()->startOfMonth()->subMonthNoOverflow()), $pastTicket->created_at->toDateTimeString());

        $otherFirstStartedAt = $leeJihoon->lessons()->where('pt_ticket_id', '!=', $pastTicket->id)->min('scheduled_started_at');
        $this->assertTrue($pastTicket->lessons()->max('scheduled_ended_at') < $otherFirstStartedAt);

        $myTrainerNames = collect($this->actingAs(User::query()->findOrFail($leeJihoon->user_id))->json('get', '/api/trainers', ['is_mine' => 1, 'per_page' => 50])->assertStatus(200)->json('data'))->pluck('name');
        $this->assertNotEmpty($myTrainerNames);
        $this->assertNotContains(TestSeeder::LEE_JIHOON_PAST_TRAINER, $myTrainerNames);

        // 대표 숫자 카드 재등록률은 이지훈을 빼고 센 값과 같다 (끝난 일반 이용권이 있는 강남점 회원이 모두 일반 이용권을 두 개 이상 가져 이지훈이 들어가도 그대로다)
        $rate = $this->actingAs(Center::query()->where('code', 'KS482')->firstOrFail()->owner)->json('get', '/api/owner/center-users/summary')->assertStatus(200)->json('data.re_registration_rate');
        $normalTicket = fn ($ptTicketQuery) => $ptTicketQuery->where('type', PtProductType::NORMAL);
        $otherEndedQuery = CenterUser::query()
            ->where('center_id', $leeJihoon->center_id)
            ->whereKeyNot($leeJihoon->id)
            ->whereHas('ptTickets', fn ($ptTicketQuery) => $normalTicket($ptTicketQuery)->ended());
        $this->assertEquals((int) round($otherEndedQuery->clone()->whereHas('ptTickets', $normalTicket, '>=', 2)->count() / $otherEndedQuery->clone()->count() * 100), $rate);
    }
}
