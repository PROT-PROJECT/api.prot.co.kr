<?php

namespace Tests\Concerns;

use App\Enums\NoticeAudience;
use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Notice;
use App\Models\NoticeView;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Support\Collection;

/*
 * TestSeeder 가 만든 13 소식 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 새벽, 자정 직후, 새해 첫 날)가 같이 쓴다.
 * 게시일, 기간, 조회 날짜가 시더를 돌린 날짜와 시각 기준이라 이번 달, 지난 달 조회수와 오늘 게시한 글이 날짜, 시각에 따라 깨지는 것을 같은 단언으로 확인한다
 */
trait AssertsSeededNoticeScreens
{
    private function getSeededNoticeCenter(): Center
    {
        return Center::query()->where('code', 'KS482')->firstOrFail();
    }

    private function getSeededNoticeOwner(): Owner
    {
        return Owner::query()->findOrFail($this->getSeededNoticeCenter()->owner_id);
    }

    private function getSeededNoticeUser(): User
    {
        return User::query()->findOrFail(CenterUser::query()->where('center_id', $this->getSeededNoticeCenter()->id)->where('name', '이지훈')->sole()->user_id);
    }

    private function getSeededNoticeTrainer(): Trainer
    {
        return Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
    }

    /*
     * 대표 공지 이벤트01 표: 최신순 첫 7행이 화면 행 그대로다 (분류, 제목, 노출 대상, 게시일, 상태, 조회수, 상단 고정 압정, 기간 줄, 작성자).
     * 게시일은 Figma 2026.05.20 을 오늘로 옮긴 날이고, 임시저장 행은 게시일 대신 작성일(22일 전)이다
     */
    protected function assertGangnamNoticeBoard(): void
    {
        $today = today();
        $rows = collect($this->actingAs($this->getSeededNoticeOwner())->json('get', '/api/owner/notices', ['per_page' => 7])->assertStatus(200)->json('data'));

        $this->assertEquals(array_keys(TestSeeder::NOTICE_BOARD_VIEW_COUNTS), $rows->pluck('title')->all());
        $this->assertEquals(array_values(TestSeeder::NOTICE_BOARD_VIEW_COUNTS), $rows->pluck('view_count')->all());
        $this->assertEquals([NoticeType::NOTICE, NoticeType::EVENT, NoticeType::NOTICE, NoticeType::EVENT, NoticeType::NOTICE, NoticeType::EVENT, NoticeType::NOTICE], $rows->pluck('type')->all());
        $this->assertEquals(
            [NoticeStatus::PUBLISHED, NoticeStatus::PUBLISHED, NoticeStatus::PUBLISHED, NoticeStatus::SCHEDULED, NoticeStatus::PUBLISHED, NoticeStatus::ENDED, NoticeStatus::DRAFT],
            $rows->pluck('status')->all()
        );
        $this->assertEquals(
            [[NoticeAudience::ALL], [NoticeAudience::PT], [NoticeAudience::PT], [NoticeAudience::ALL], [NoticeAudience::TRAINER], [NoticeAudience::ALL], [NoticeAudience::ALL]],
            $rows->pluck('audiences')->all()
        );

        $publishedDays = [$today, $today->copy()->subDays(2), $today->copy()->subDays(6), $today->copy()->addDays(12), $today->copy()->subDays(14), $today->copy()->subDays(19)];
        $this->assertEquals(
            [...collect($publishedDays)->map(fn (Carbon $day) => $day->toDateString())->all(), null],
            $rows->map(fn (array $row) => $row['published_at'] === null ? null : Carbon::parse($row['published_at'])->toDateString())->all()
        );
        // created_at 은 UTC ISO 글자로 내려가 지금 시간대 날짜로 본다
        $this->assertEquals($today->copy()->subDays(22)->toDateString(), Carbon::parse($rows[6]['created_at'])->setTimezone(config('app.timezone'))->toDateString());

        // 상단 고정 압정은 첫 행, 기간 줄은 둘 다 있는 여름맞이 PT (05.18 - 06.30), 친구 추천 이벤트 (06.01 - 06.30) 행이다
        $this->assertEquals([1, 0, 0, 0, 0, 0, 0], $rows->pluck('is_banner')->all());
        $this->assertEquals(
            [null, [$today->copy()->subDays(2)->toDateString(), $today->copy()->addDays(41)->toDateString()], null, [$today->copy()->addDays(12)->toDateString(), $today->copy()->addDays(41)->toDateString()], null, null, null],
            $rows->map(fn (array $row) => $row['started_on'] !== null && $row['ended_on'] !== null ? [$row['started_on'], $row['ended_on']] : null)->all()
        );
        $this->assertEquals(array_fill(0, 7, '박지훈'), $rows->pluck('owner.name')->all());
    }

    /*
     * 대표 숫자 카드와 분류 탭 건수. Figma 값(47건, 31건, 3건, 8,420)은 표 행과 맞지 않아 맞추지 않는다.
     * 이번 달과 지난 달 조회가 모두 있다 (시더를 그 달 어느 날에 돌려도)
     */
    protected function assertGangnamNoticeSummary(): void
    {
        $owner = $this->getSeededNoticeOwner();
        $summary = $this->actingAs($owner)->json('get', '/api/owner/notices/summary')->assertStatus(200)->json('data');
        $total = $this->json('get', '/api/owner/notices')->assertStatus(200)->json('meta.total');

        $this->assertEquals($total, $summary['total_count']);
        $this->assertEquals($summary['total_count'], $summary['notice_count'] + $summary['event_count']);
        $this->assertEquals([1, 1], [$summary['scheduled_count'], $summary['draft_count']]);
        $this->assertGreaterThanOrEqual(1, $summary['this_month_count']);
        $this->assertGreaterThan(0, $summary['this_month_view_count']);
        $this->assertGreaterThan(0, $summary['last_month_view_count']);
    }

    /*
     * 회원 이지훈 소식: 게시중이고 노출 대상이 맞는 강남점 글이다. 화면 예시(5월 휴무 안내, 락커룸 정기 청소 일정 12개, 여름맞이 특별 할인!, 친구 추천 시 10,000P 적립 9개)와
     * 대표 목록 행 가운데 이지훈이 볼 수 있는 글(전체 회원, 살아 있는 PT 이용권이 있어 PT 회원만)이 나온다. 트레이너 대상, 예약, 종료, 임시저장 글과 역삼점 글은 없다
     */
    protected function assertLeeJihoonNews(): void
    {
        $this->actingAs($this->getSeededNoticeUser());
        $titleCounts = $this->getSeededNewsTitleCounts('/api/notices');

        $this->assertEquals(1, $titleCounts['5월 휴무 안내 (어린이날)']);
        $this->assertEquals(12, $titleCounts['락커룸 정기 청소 일정']);
        $this->assertEquals(9, $titleCounts['친구 추천 시 10,000P 적립']);
        foreach (['여름맞이 특별 할인!', '5월 가정의 달, PT 패키지 최대 20% 할인!', '5월 시설 정기점검 안내 (러닝머신 교체)', '여름맞이 PT 10회 등록 시 2회 추가 증정 🎁', '샤워실 온수 공급 시간 변경 안내'] as $title) {
            $this->assertEquals(1, $titleCounts[$title] ?? 0, $title);
        }
        foreach (['주차장 만차 시 인근 공영주차장 이용 안내', '친구 추천 이벤트: 추천인, 신규회원 모두 1개월 무료', '4월 출석왕 이벤트 결과 발표', '개인정보 처리방침 개정 안내'] as $title) {
            $this->assertArrayNotHasKey($title, $titleCounts);
        }

        // 게시글화면: 5월 휴무 안내는 19일 전(5월 1일) 게시이고 본문 세 문단과 첨부 이미지 한 장이 있다
        $mayHoliday = Notice::query()->where('center_id', $this->getSeededNoticeCenter()->id)->where('title', '5월 휴무 안내 (어린이날)')->sole();
        $post = $this->json('get', "/api/notices/{$mayHoliday->id}")->assertStatus(200)->json('data');

        $this->assertEquals(today()->subDays(19)->toDateString(), Carbon::parse($post['published_at'])->toDateString());
        $this->assertEquals(TestSeeder::MAY_HOLIDAY_DESCRIPTION, $post['description']);
        $this->assertCount(1, $post['imgs']);

        // 이벤트 탭 배너: 5월 가정의 달 이벤트는 11일 뒤까지다 ("~ 5월 31일까지")
        $banners = $this->json('get', '/api/notices', ['is_banner' => 1, 'type' => NoticeType::EVENT])->assertStatus(200)->json('data');
        $this->assertEquals(
            [['5월 가정의 달, PT 패키지 최대 20% 할인!', today()->addDays(11)->toDateString()]],
            collect($banners)->map(fn (array $banner) => [$banner['title'], $banner['ended_on']])->all()
        );
    }

    /*
     * 트레이너 김민수 헬스장 소식: 강남점 글 가운데 노출 대상에 전체 회원이나 트레이너가 있는 게시중 글이다 (화면 예시, 주차장 안내, 전체 회원 글).
     * PT 회원만 고른 대표 목록 행은 없다
     */
    protected function assertKimMinsuNews(): void
    {
        $this->actingAs($this->getSeededNoticeTrainer());
        $titleCounts = $this->getSeededNewsTitleCounts('/api/trainer/notices');

        $this->assertEquals(
            ['주차장 만차 시 인근 공영주차장 이용 안내' => 1, '5월 휴무 안내 (어린이날)' => 1, '락커룸 정기 청소 일정' => 12, '여름맞이 특별 할인!' => 1, '친구 추천 시 10,000P 적립' => 9, '5월 가정의 달, PT 패키지 최대 20% 할인!' => 1],
            collect($titleCounts)->only(['주차장 만차 시 인근 공영주차장 이용 안내', '5월 휴무 안내 (어린이날)', '락커룸 정기 청소 일정', '여름맞이 특별 할인!', '친구 추천 시 10,000P 적립', '5월 가정의 달, PT 패키지 최대 20% 할인!'])->all()
        );
        $this->assertEquals(1, $titleCounts['5월 시설 정기점검 안내 (러닝머신 교체)'] ?? 0);
        foreach (['여름맞이 PT 10회 등록 시 2회 추가 증정 🎁', '샤워실 온수 공급 시간 변경 안내'] as $title) {
            $this->assertArrayNotHasKey($title, $titleCounts);
        }
    }

    /*
     * 15 알림 시더의 공지 알림은 13 공지 시더의 강남점 글을 가리키고, 받은 사람이 그 게시글을 열 수 있다 (푸시를 누르면 그 게시글로 간다).
     * 알림을 보낸 글은 푸시를 켰고 보낸 시각이 있다
     */
    protected function assertSeededNoticeNotifications(): void
    {
        $gangnamId = $this->getSeededNoticeCenter()->id;
        $accounts = [
            '/api/notices' => [$this->getSeededNoticeUser(), ['5월 휴무 안내 (어린이날)', '4월 휴무 안내', '3월 휴무 안내']],
            '/api/trainer/notices' => [$this->getSeededNoticeTrainer(), ['5월 휴무 안내 (어린이날)', '4월 휴무 안내']],
        ];

        foreach ($accounts as $uri => [$account, $titles]) {
            $notifications = $account->notifications()->where('type', NotificationType::NOTICE_PUBLISHED)->orderByDesc('created_at')->get();

            $this->assertEquals($titles, $notifications->pluck('title')->all(), $account->name);

            foreach ($notifications as $notification) {
                $notice = $notification->notifiable;

                $this->assertInstanceOf(Notice::class, $notice, $notification->title);
                $this->assertEquals([$notification->title, $gangnamId, 1], [$notice->title, $notice->center_id, $notice->is_push], $notification->title);
                $this->assertNotNull($notice->pushed_at, $notification->title);
                $this->actingAs($account)->json('get', "{$uri}/{$notice->id}")->assertStatus(200);
            }
        }
    }

    /*
     * 글과 조회 기록은 시더를 돌린 시각보다 앞이다. 게시 시각이 지금 뒤인 글은 예약 글 하나다.
     * 조회는 그 글을 게시한 날부터 오늘(종료된 글은 끝 날)까지다
     */
    protected function assertSeededNoticeTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->assertEquals(0, Notice::withTrashed()->where('created_at', '>', $now)->count());
        $this->assertEquals(['친구 추천 이벤트: 추천인, 신규회원 모두 1개월 무료'], Notice::query()->where('published_at', '>', $now)->pluck('title')->all());

        $viewedRanges = NoticeView::query()
            ->selectRaw('notice_id, min(viewed_on) as first_viewed_on, max(viewed_on) as last_viewed_on')
            ->groupBy('notice_id')
            ->get();
        $notices = Notice::withTrashed()->whereIn('id', $viewedRanges->pluck('notice_id'))->get()->keyBy('id');

        foreach ($viewedRanges as $viewedRange) {
            $notice = $notices[$viewedRange->notice_id];
            $lastViewableOn = $notice->ended_on ?? today()->toDateString();

            $this->assertGreaterThanOrEqual(Carbon::parse($notice->published_at)->toDateString(), $viewedRange->first_viewed_on, $notice->title);
            $this->assertLessThanOrEqual(min($lastViewableOn, today()->toDateString()), $viewedRange->last_viewed_on, $notice->title);
        }
    }

    /*
     * 예약 작업(notices:push)을 돌려도 시더의 게시중 글은 다시 알리지 않는다 (푸시를 켠 게시중 글은 보낸 시각이 있다).
     * 푸시를 켠 예약 글(친구 추천 이벤트)은 아직 발행 전이다. 작업이 알림을 만들 수 있어 마지막에 본다
     */
    protected function assertSeededNoticesNotPushedAgain(): void
    {
        $this->fakeFcm();
        $notificationCount = Notification::query()->count();

        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals($notificationCount, Notification::query()->count());
        $this->assertEquals(0, Notice::query()->where('is_push', 1)->whereNull('pushed_at')->published()->count());
    }

    // 소식 목록 전체의 제목별 글 수 (제목 => 수)
    private function getSeededNewsTitleCounts(string $uri): array
    {
        $titles = collect($this->json('get', $uri, ['per_page' => 100])->assertStatus(200)->json('data'))->pluck('title');

        return $titles->countBy()->all();
    }
}
