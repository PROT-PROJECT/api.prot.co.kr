<?php

namespace Tests\Concerns;

use App\Enums\LessonStatus;
use App\Enums\UserStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

/*
 * TestSeeder 가 만든 11 회원과 트레이너 관리 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 새벽, 자정 직후, 밤)가 같이 쓴다.
 * 이번 달, 오늘 수업, 연결 시각이 시더를 돌린 날짜와 시각 기준이라 날짜, 시각에 따라 깨지는 것을 같은 단언으로 확인한다
 */
trait AssertsSeededUserScreens
{
    private function getSeededGangnam(): Center
    {
        return Center::query()->where('code', 'KS482')->firstOrFail();
    }

    private function getSeededKimMinsu(): Trainer
    {
        return Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
    }

    private function getSeededCenterUserOf(string $name): CenterUser
    {
        return CenterUser::query()->where('center_id', $this->getSeededGangnam()->id)->where('name', $name)->sole();
    }

    /*
     * 트레이너 김민수 회원 목록 (회원_트레이너). Figma 행 이지훈(오늘 19:00, 이용중), 박지영(오늘 8:00, 만료임박), 정태호(신규), 서나래(만료)가 있다.
     * 오늘 일정의 회원(08 시더)이 최근활동순으로 앞에 온다. 칩 인원을 더하면 총 인원이다 (Figma 전체 24 는 시더 연결 수와 다르다)
     */
    protected function assertKimMinsuUserList(): void
    {
        $response = $this->actingAs($this->getSeededKimMinsu())->json('get', '/api/trainer/users', ['per_page' => 100])->assertStatus(200);
        $rows = collect($response->json('data'))->keyBy('center_user.name');

        $this->assertEquals($response->json('total_count'), array_sum($response->json('status_counts')));
        $this->assertEquals($response->json('total_count'), $response->json('meta.total'));

        $this->assertEquals([UserStatus::ACTIVE, today()->setTime(19, 0)->format('Y-m-d H:i:s'), 11], [$rows['이지훈']['status'], $rows['이지훈']['last_activity_at'], $rows['이지훈']['lesson_number']]);
        $this->assertEquals([UserStatus::EXPIRING, today()->setTime(8, 0)->format('Y-m-d H:i:s')], [$rows['박지영']['status'], $rows['박지영']['last_activity_at']]);
        $this->assertEquals([UserStatus::NEW, today()->setTime(14, 0)->format('Y-m-d H:i:s')], [$rows['정태호']['status'], $rows['정태호']['last_activity_at']]);
        $this->assertEquals(UserStatus::EXPIRED, $rows['서나래']['status']);

        $todayNames = collect(TestSeeder::KIM_MINSU_TODAY_LESSONS)->sortKeysDesc()->unique()->values()->all();
        $this->assertEquals($todayNames, $rows->keys()->take(count($todayNames))->all());

        // 최근활동순: 활동 시각이 있는 행 먼저 늦은 것부터
        $activities = $rows->pluck('last_activity_at')->filter()->values();
        $this->assertEquals($activities->sortDesc()->values()->all(), $activities->all());
        $this->assertCount($activities->count(), $rows->take($activities->count())->filter(fn (array $row) => $row['last_activity_at'] !== null));
    }

    /*
     * 트레이너 회원 상세(회원정보_트레이너)와 대표 회원별 정보 패널의 이지훈: 요약 "11번째", "이용중", 오늘의 PT(19:00, 11회차, 08 시더가 진행 중으로 바꿨다),
     * 코칭 메모와 마지막 수정 시각. 마지막 수정은 김민수와 이어진 뒤이고 시더를 돌린 시각보다 앞이다
     */
    protected function assertLeeJihoonUserDetail(): void
    {
        $kimMinsu = $this->getSeededKimMinsu();
        $leeJihoon = $this->getSeededCenterUserOf('이지훈');
        $data = $this->actingAs($kimMinsu)->json('get', "/api/trainer/users/{$leeJihoon->id}")->assertStatus(200)->json('data');

        $this->assertEquals([UserStatus::ACTIVE, 11, TestSeeder::LEE_JIHOON_COACHING_MEMO], [$data['status'], $data['lesson_number'], $data['coaching_memo']]);
        $this->assertEquals(
            [11, today()->setTime(19, 0)->format('Y-m-d H:i:s'), LessonStatus::IN_PROGRESS],
            [$data['today_lesson']['round'], $data['today_lesson']['scheduled_started_at'], $data['today_lesson']['status']]
        );

        $trainerUser = TrainerUser::query()->where('trainer_id', $kimMinsu->id)->where('center_user_id', $leeJihoon->id)->sole();
        $this->assertTrue(Carbon::parse($data['memo_updated_at'])->lt(now()));
        $this->assertTrue(Carbon::parse($data['memo_updated_at'])->gt(Carbon::parse($trainerUser->created_at)));

        $centerTrainer = CenterTrainer::query()->where('center_id', $leeJihoon->center_id)->where('trainer_id', $kimMinsu->id)->sole();
        $owner = $this->getSeededGangnam()->owner;
        $panel = $this->actingAs($owner)->json('get', "/api/owner/center-trainers/{$centerTrainer->id}/users/{$leeJihoon->id}")->assertStatus(200)->json('data');

        $this->assertEquals([11, TestSeeder::LEE_JIHOON_COACHING_MEMO, $data['memo_updated_at']], [$panel['lesson_number'], $panel['coaching_memo'], $panel['memo_updated_at']]);
        $this->assertArrayNotHasKey('today_lesson', $panel);
    }

    /*
     * 대표 회원 관리 (숫자 카드, 탭 인원, 회원 표). 표 행의 이메일, 회원권 칸, 담당 트레이너와 진행 횟수, 방문 수, 연동필요는 Figma 행 값이다.
     * 연동필요는 송예진만이다 (00 시더가 박서연, 한지원, 노수민, 유다인을 앱 회원으로 두었다)
     */
    protected function assertGangnamUserBoard(): void
    {
        $owner = $this->getSeededGangnam()->owner;
        $summary = $this->actingAs($owner)->json('get', '/api/owner/center-users/summary')->assertStatus(200)->json('data');

        $this->assertEquals($summary['total_count'], array_sum($summary['status_counts']));
        $this->assertGreaterThanOrEqual(1, $summary['joined_this_month_count']);
        foreach ([UserStatus::ACTIVE, UserStatus::EXPIRING, UserStatus::EXPIRED, UserStatus::DORMANT] as $status) {
            $this->assertGreaterThanOrEqual(1, $summary['status_counts'][$status], $status);
        }
        $this->assertEquals(
            CenterUser::query()->where('center_id', $owner->center_id)->whereHas('ptTickets', fn ($ptTicketQuery) => $ptTicketQuery->alive())->count(),
            $summary['pt_active_count']
        );
        $this->assertIsInt($summary['re_registration_rate']);

        // 행을 이름으로 찾으므로 이름이 겹치면 행이 하나로 합쳐져 다른 회원 값을 본다. 시더 회원 이름이 겹치지 않는지 먼저 본다.
        // 03 대시보드 앱 이용중 회원을 채운 앱 회원이 있어 한 페이지에 모두 받는다
        $boardRows = collect($this->json('get', '/api/owner/center-users', ['per_page' => 1000])->assertStatus(200)->json('data'));
        $this->assertCount($summary['total_count'], $boardRows);
        $this->assertEquals([], $boardRows->pluck('name')->duplicates()->values()->all(), '대표 회원 표에 이름이 같은 회원이 있다');
        $rows = $boardRows->keyBy('name');

        // 이메일 (UserBoard 행)
        foreach (TestSeeder::OWNER_BOARD_EMAILS + ['송예진' => 'yejin@gmail.com'] as $name => $email) {
            $this->assertEquals($email, $rows[$name]['email'], $name);
        }

        // 회원권 칸, 담당 트레이너 칸 [이용권 이름, 트레이너, 진행 횟수, 총 횟수]
        $ticketRows = [
            '박서연' => ['PT 24회', '김민수', 18, 24], '정태우' => ['PT 12회', '이서연', 5, 12], '한지원' => ['PT 24회', '김민수', 22, 24],
            '임수아' => ['PT 12회', '박정호', 3, 12], '조현우' => ['PT 6회', '최유리', 4, 6], '유다인' => ['PT 24회', '박정호', 15, 24],
        ];
        foreach ($ticketRows as $name => $expected) {
            $ptTicket = $rows[$name]['pt_ticket'];
            $this->assertEquals($expected, [$ptTicket['name'], $ptTicket['trainer']['name'], $ptTicket['used_count'], $ptTicket['lesson_count']], $name);
        }

        // 트레이너가 없는 정기권 회원, 12회를 모두 완료해 만료인 김재현
        $this->assertEquals(['정기 1개월', null], [$rows['송예진']['membership']['name'], $rows['송예진']['pt_ticket']]);
        $this->assertEquals(['정기 3개월', null], [$rows['노수민']['membership']['name'], $rows['노수민']['pt_ticket']]);
        $this->assertEquals([UserStatus::EXPIRED, null], [$rows['김재현']['status'], $rows['김재현']['pt_ticket']]);

        // 상태와 방문 수
        $this->assertEquals([UserStatus::EXPIRING, 20, today()->subDay()->setTime(19, 0)->format('Y-m-d H:i:s')], [$rows['정태우']['status'], $rows['정태우']['check_in_count'], $rows['정태우']['last_checked_in_at']]);
        $this->assertEquals(UserStatus::EXPIRING, $rows['임수아']['status']);
        $this->assertEquals(UserStatus::DORMANT, $rows['조현우']['status']);
        $this->assertEquals([UserStatus::ACTIVE, 40], [$rows['유다인']['status'], $rows['유다인']['check_in_count']]);

        // 연동필요
        $this->assertEquals([null, 0], [$rows['송예진']['user_id'], $rows['송예진']['check_in_count']]);
        $this->assertEquals(['송예진'], $rows->filter(fn (array $row) => $row['user_id'] === null)->keys()->all());
    }

    /*
     * 대표 트레이너 관리 (숫자 카드, 탭 인원, 트레이너 표). 이번 달 입사 트레이너가 있고 ("+1 이번달"), 김민수는 3년차다 (24.11.02 입사 2026.11.19 기준 3년차와 같은 계산).
     * 김민수 담당 회원 수는 트레이너앱 회원 목록 총 인원과 같고, 1회 PT 매출은 이번 달 1회 이용권 결제다 (10 시더의 정산 결제가 이번 달에 드는 4일부터 1건 이상)
     */
    protected function assertGangnamTrainerBoard(): void
    {
        $gangnam = $this->getSeededGangnam();
        $kimMinsu = $this->getSeededKimMinsu();
        $summary = $this->actingAs($gangnam->owner)->json('get', '/api/owner/center-trainers/summary')->assertStatus(200)->json('data');

        $this->assertEquals(CenterTrainer::query()->where('center_id', $gangnam->id)->count(), $summary['total_count']);
        $this->assertEquals($summary['total_count'], array_sum($summary['status_counts']));
        $this->assertEquals(1, $summary['joined_this_month_count']);

        $rows = collect($this->json('get', '/api/owner/center-trainers', ['per_page' => 100])->assertStatus(200)->json('data'))->keyBy('trainer.name');
        $this->assertEquals(today()->startOfMonth()->toDateString(), $rows[TestSeeder::THIS_MONTH_JOINED_TRAINER]['joined_on']);

        $kimMinsuRow = $rows['김민수'];
        $this->assertEquals(3, $kimMinsuRow['tenure_years']);
        $trainerUserCount = $this->actingAs($kimMinsu)->json('get', '/api/trainer/users')->assertStatus(200)->json('total_count');
        $this->assertEquals($trainerUserCount, $kimMinsuRow['user_count']);

        $singlePtPayments = Payment::query()
            ->where('center_id', $gangnam->id)
            ->where('trainer_id', $kimMinsu->id)
            ->whereSinglePt()
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->toDateString());
        $this->assertEquals([(int) $singlePtPayments->clone()->sum('amount'), $singlePtPayments->clone()->count()], [$kimMinsuRow['single_pt_amount'], $kimMinsuRow['single_pt_count']]);

        if (today()->day >= 4) {
            $this->assertGreaterThanOrEqual(1, $kimMinsuRow['single_pt_count']);
        }
    }

    /*
     * 명부 행의 회원권, PT 이용권(시작일), 결제(결제 시각), 트레이너 연결(이어진 시각), 수업(예정 시작 시각)은 그 회원의 가입일보다 앞에 생기지 않는다 (11).
     * 날짜로 비교한다. 지운 회원권, 이용권도 본다
     */
    protected function assertRecordsAfterJoinedOn(): void
    {
        $beforeJoined = collect([
            ...Membership::withTrashed()->with('centerUser')->get()->map(fn (Membership $membership) => ['회원권', $membership->centerUser, $membership->started_on]),
            ...PtTicket::withTrashed()->with('centerUser')->get()->map(fn (PtTicket $ptTicket) => ['이용권', $ptTicket->centerUser, $ptTicket->started_on]),
            ...Payment::query()->with('centerUser')->get()->map(fn (Payment $payment) => ['결제', $payment->centerUser, $payment->paid_at]),
            ...TrainerUser::query()->with('centerUser')->get()->map(fn (TrainerUser $trainerUser) => ['연결', $trainerUser->centerUser, Carbon::parse($trainerUser->created_at)->format('Y-m-d H:i:s')]),
            ...Lesson::query()->with('centerUser')->get()->map(fn (Lesson $lesson) => ['수업', $lesson->centerUser, $lesson->scheduled_started_at]),
        ])
            ->filter(fn (array $record) => Carbon::parse($record[2])->toDateString() < $record[1]->joined_on)
            ->map(fn (array $record) => "{$record[0]} {$record[1]->name} {$record[2]} (가입 {$record[1]->joined_on})");

        $this->assertEquals([], $beforeJoined->values()->all());
    }
}
