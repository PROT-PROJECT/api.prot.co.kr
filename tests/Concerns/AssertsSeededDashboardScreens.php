<?php

namespace Tests\Concerns;

use App\Enums\UserStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Conversation;
use App\Models\Exercise;
use App\Models\LessonJournal;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use Database\Seeders\TestSeeder;

trait AssertsSeededDashboardScreens
{
    private function getDashboardOwner(): Owner
    {
        return Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
    }

    private function getDashboardCenter(string $name): Center
    {
        return Center::query()->where('name', $name)->firstOrFail();
    }

    protected function assertGangnamDashboardKpis(): void
    {
        $this->actingAs($this->getDashboardOwner())
            ->json('get', '/api/owner/dashboard')
            ->assertStatus(200)
            ->assertJsonPath('data', [
                'started_at' => today()->startOfMonth()->toDateString(),
                'ended_at' => today()->toDateString(),
                'app_user_count' => TestSeeder::DASHBOARD_APP_USER_COUNT,
                'app_user_change' => 9,
                'pt_ticket_count' => TestSeeder::DASHBOARD_PT_TICKET_COUNT,
                'pt_ticket_change_rate' => 12.7,
                'check_in_count' => TestSeeder::DASHBOARD_CHECK_IN_COUNT,
                'check_in_change_rate' => 20.1,
                'pending_inquiry_count' => count(TestSeeder::INQUIRY_PANEL_ROWS) + 1,
                'pending_inquiry_change' => TestSeeder::DASHBOARD_PENDING_INQUIRY_CHANGE,
            ]);

        $gangnamRows = CenterUser::query()->with('user')->where('center_id', $this->getDashboardCenter('스트롱핏 강남점')->id)->get();
        $this->assertCount(TestSeeder::DASHBOARD_APP_USER_COUNT + 2, $gangnamRows);
        $this->assertEquals(['송예진'], $gangnamRows->whereNull('user_id')->pluck('name')->all());
        $this->assertCount(1, $gangnamRows->filter(fn (CenterUser $centerUser) => $centerUser->user?->deleted_at !== null));
    }

    protected function assertGangnamLessonJournals(): void
    {
        $this->actingAs($this->getDashboardOwner());
        $rows = collect($this->json('get', '/api/owner/dashboard/lesson-journals', ['per_page' => 50])->assertStatus(200)->json('data'));

        $writtenAts = $rows->pluck('written_at');
        $this->assertEquals($writtenAts->sortDesc()->values()->all(), $writtenAts->all());

        $pairs = collect(TestSeeder::DASHBOARD_JOURNALS)->map(fn (array $journal) => [$journal[0], $journal[1]])->all();
        $this->assertEquals(
            collect(TestSeeder::DASHBOARD_JOURNALS)->map(fn (array $journal) => [$journal[0], $journal[1], $journal[2], array_key_first($journal[5]), now()->subMinutes($journal[3])->format('Y-m-d H:i:s'), $journal[4]])->all(),
            $rows->filter(fn (array $row) => in_array([$row['lesson']['trainer']['name'], $row['lesson']['center_user']['name']], $pairs, true))
                ->map(fn (array $row) => [$row['lesson']['trainer']['name'], $row['lesson']['center_user']['name'], $row['body_part'], $row['exercises'][0]['exercise']['name'], $row['written_at'], $row['review']])
                ->values()
                ->all()
        );

        $cardRows = collect($this->json('get', '/api/owner/dashboard/lesson-journals', ['per_page' => 4])->assertStatus(200)->json('data'));
        $this->assertEquals($rows->take(4)->pluck('id')->all(), $cardRows->pluck('id')->all());

        $gangnamId = $this->getDashboardCenter('스트롱핏 강남점')->id;
        $journalQuery = fn (int $centerId) => LessonJournal::query()->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->where('center_id', $centerId));
        $this->assertEquals($journalQuery($gangnamId)->whereNotNull('written_at')->count(), $rows->count());
        $this->assertTrue($journalQuery($gangnamId)->whereNull('written_at')->exists());
        $this->assertTrue($journalQuery($this->getDashboardCenter('짐무드 선릉점')->id)->whereNotNull('written_at')->exists());

        $this->assertEquals(0, Exercise::query()->whereIn('name', array_keys(TestSeeder::DASHBOARD_JOURNAL_EXERCISES))->count());
        $this->assertEquals(count(TestSeeder::DASHBOARD_JOURNAL_EXERCISES), Exercise::onlyTrashed()->whereIn('name', array_keys(TestSeeder::DASHBOARD_JOURNAL_EXERCISES))->count());
    }

    protected function assertKimMinsuHomeSummary(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();

        $this->actingAs($kimMinsu)->json('get', '/api/trainer/home')->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
        $this->assertTrue(Conversation::query()->whereListedForTrainer($kimMinsu, $this->getDashboardCenter('짐무드 선릉점')->id)->whereHasUnreadFor($kimMinsu)->exists());
    }

    protected function assertGangnamUserBoardWithAppUsers(): void
    {
        $this->actingAs($this->getDashboardOwner());
        $summary = $this->json('get', '/api/owner/center-users/summary')->assertStatus(200)->json('data');

        foreach (TestSeeder::OWNER_BOARD_STATUS_COUNTS as $status => $count) {
            $this->assertEquals($count, $summary['status_counts'][$status], $status);
        }
        $this->assertEquals($summary['total_count'] - array_sum(TestSeeder::OWNER_BOARD_STATUS_COUNTS), $summary['status_counts'][UserStatus::ACTIVE]);

        $isAppUser = fn (string $name) => str_starts_with($name, TestSeeder::APP_USER_NAME_PREFIX . ' ');
        $firstPage = collect($this->json('get', '/api/owner/center-users')->assertStatus(200)->json('data'));
        $this->assertCount(10, $firstPage);
        $this->assertFalse($firstPage->contains(fn (array $row) => $isAppUser($row['name'])));

        $gangnamRows = CenterUser::withTrashed()->where('center_id', $this->getDashboardCenter('스트롱핏 강남점')->id)->get();
        [$appUsers, $namedUsers] = $gangnamRows->partition(fn (CenterUser $centerUser) => $isAppUser($centerUser->name));
        $this->assertTrue($appUsers->max('joined_on') < $namedUsers->min('joined_on'));
        $this->assertEquals($namedUsers->whereNull('deleted_at')->where('joined_on', '>=', today()->startOfMonth()->toDateString())->count(), $summary['joined_this_month_count']);

        $appUsers->load(['checkIns', 'ptTickets']);
        $invalidCheckIns = $appUsers->flatMap(fn (CenterUser $centerUser) => $centerUser->checkIns->reject(fn (CheckIn $checkIn) => $checkIn->checked_in_on >= $centerUser->joined_on
            && $checkIn->checked_in_at >= $centerUser->linked_at
            && $centerUser->ptTickets->contains(fn (PtTicket $ptTicket) => $ptTicket->started_on <= $checkIn->checked_in_on
                && $checkIn->checked_in_on <= $ptTicket->expired_on
                && $ptTicket->created_at->format('Y-m-d H:i:s') <= $checkIn->checked_in_at)));
        $this->assertCount(0, $invalidCheckIns, $invalidCheckIns->pluck('id')->toJson());
    }

    protected function assertDashboardRecordsBeforeNow(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->assertEquals(0, CheckIn::query()->where('checked_in_at', '>', $now)->count());
        $this->assertEquals(0, CheckIn::query()->whereNotNull('checked_out_at')->where(fn ($query) => $query->where('checked_out_at', '>', $now)->orWhereColumn('checked_out_at', '<', 'checked_in_at'))->count());
        $this->assertEquals(0, PtTicket::withTrashed()->where('created_at', '>', $now)->count());

        $mismatchedPayments = Payment::query()->with('ptTicket')->whereNotNull('pt_ticket_id')->get()
            ->reject(fn (Payment $payment) => $payment->ptTicket->created_at->format('Y-m-d H:i:s') === $payment->paid_at);
        $this->assertCount(0, $mismatchedPayments, $mismatchedPayments->pluck('id')->toJson());
    }
}
