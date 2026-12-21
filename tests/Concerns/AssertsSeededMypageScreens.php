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

trait AssertsSeededMypageScreens
{
    private function getSeededMypageCenterUser(): CenterUser
    {
        return CenterUser::query()->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)->where('name', '이지훈')->sole();
    }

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

        $rate = $this->actingAs(Center::query()->where('code', 'KS482')->firstOrFail()->owner)->json('get', '/api/owner/center-users/summary')->assertStatus(200)->json('data.re_registration_rate');
        $normalTicket = fn ($ptTicketQuery) => $ptTicketQuery->where('type', PtProductType::NORMAL);
        $otherEndedQuery = CenterUser::query()
            ->where('center_id', $leeJihoon->center_id)
            ->whereKeyNot($leeJihoon->id)
            ->whereHas('ptTickets', fn ($ptTicketQuery) => $normalTicket($ptTicketQuery)->ended());
        $this->assertEquals((int) round($otherEndedQuery->clone()->whereHas('ptTickets', $normalTicket, '>=', 2)->count() / $otherEndedQuery->clone()->count() * 100), $rate);
    }
}
