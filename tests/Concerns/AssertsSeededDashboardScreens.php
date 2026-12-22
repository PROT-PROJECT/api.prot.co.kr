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

/*
 * TestSeeder 가 만든 03 홈과 대시보드 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 새벽, 자정 직후, 밤, 오늘 수업 사이)가 같이 쓴다.
 * KPI 의 처음 기간(이번달 1일 ~ 오늘)과 비교 날(한 달 앞 같은 날), 오늘 수업의 완료 여부, 일지 작성 시각이 시더를 돌린 날짜와 시각 기준이라 같은 단언으로 확인한다
 */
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

    /*
     * 대표 대시보드 KPI 카드: 앱 이용중 회원 312명 +9 명, PT 등록 186 건 +12.7%, 일일 앱 출석 161 명 +20.1%, 응답 대기 요청 6 건 -3 건.
     * 강남점 명부에는 세지 않는 앱 미연동 행(송예진)과 탈퇴한 회원의 행이 하나씩 더 있다
     */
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

    /*
     * 방금 작성된 수업 일지 카드: 김민수 → 박서연(하체, 스쿼트, 12분 전), 이서연 → 정태우(상체, 등, 1시간 전), 박정호 → 임수아(코어, 안정성, 2시간 전),
     * 김민수 → 한지원(하체, 재활, 3시간 전)이 최근 작성 순서대로다. 08 시더 일지(오늘 08:00 박지영)가 시더를 돌린 시각에 따라 그 사이에 들 수 있고,
     * 카드(per_page 4)는 가장 최근 4개다. 작성 전 일지(오늘 19:00 이지훈 진행 중)와 짐무드 선릉점 일지는 나오지 않는다.
     * 칩 두 번째 값의 운동은 운동 라이브러리에 보이지 않는 지운 운동이다 (정해야할것 03-D)
     */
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

    // 트레이너 김민수 홈 문의 카드 "1 응답": 강남점 이수민 대화 하나다. 짐무드 선릉점 대화의 읽지 않은 메시지는 지금 센터가 아니라 세지 않는다
    protected function assertKimMinsuHomeSummary(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();

        $this->actingAs($kimMinsu)->json('get', '/api/trainer/home')->assertStatus(200)->assertJsonPath('data.unread_conversation_count', 1);
        $this->assertTrue(Conversation::query()->whereListedForTrainer($kimMinsu, $this->getDashboardCenter('짐무드 선릉점')->id)->whereHasUnreadFor($kimMinsu)->exists());
    }

    /*
     * 대시보드 KPI 를 채운 앱 회원이 대표 회원 관리를 바꾸는 값 (11). 상태 탭은 만료 임박 18, 만료 12, 휴면 24 가 Figma 그대로이고 나머지가 이용중이다 (Figma 이용중 186 은 맞추지 않는다).
     * 앱 회원의 가입일은 화면 예시 회원보다 앞이라 가입일 최근순 첫 화면(10행)에 나오지 않고 이번달 가입 수에 들지 않는다.
     * 앱 회원 출석은 그 회원의 가입일, 앱 연결 뒤이고 그날 기간 안인 이용권을 그 전에 샀다
     */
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

    // 대시보드 KPI 를 채운 출석과 이용권은 시더를 돌린 시각 뒤에 있지 않다 (04 시더는 그 시각 전에 돌리면 지금 입장한 출석을 둔다). 출석은 퇴장 전이거나 입장 뒤에 퇴장했다.
    // 이용권을 만든 시각(created_at)은 산 시각이다
    protected function assertDashboardRecordsBeforeNow(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->assertEquals(0, CheckIn::query()->where('checked_in_at', '>', $now)->count());
        $this->assertEquals(0, CheckIn::query()->whereNotNull('checked_out_at')->where(fn ($query) => $query->where('checked_out_at', '>', $now)->orWhereColumn('checked_out_at', '<', 'checked_in_at'))->count());
        $this->assertEquals(0, PtTicket::withTrashed()->where('created_at', '>', $now)->count());

        // 결제를 남긴 이용권은 결제 시각에 샀다 (PT 등록 건수가 결제 내역과 같은 날로 센다)
        $mismatchedPayments = Payment::query()->with('ptTicket')->whereNotNull('pt_ticket_id')->get()
            ->reject(fn (Payment $payment) => $payment->ptTicket->created_at->format('Y-m-d H:i:s') === $payment->paid_at);
        $this->assertCount(0, $mismatchedPayments, $mismatchedPayments->pluck('id')->toJson());
    }
}
