<?php

namespace Tests\Feature;

use App\Models\Owner;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TestSeeder;
use Tests\BaseTestCase;
use Tests\Concerns\AssertsSeededBookingScreens;
use Tests\Concerns\AssertsSeededConsultationScreens;
use Tests\Concerns\AssertsSeededDashboardScreens;
use Tests\Concerns\AssertsSeededInquiryScreens;
use Tests\Concerns\AssertsSeededLessonScreens;
use Tests\Concerns\AssertsSeededMessageScreens;
use Tests\Concerns\AssertsSeededMypageScreens;
use Tests\Concerns\AssertsSeededNoticeScreens;
use Tests\Concerns\AssertsSeededPaymentScreens;
use Tests\Concerns\AssertsSeededRoutineScreens;
use Tests\Concerns\AssertsSeededTrainerScreens;
use Tests\Concerns\AssertsSeededUserScreens;

/*
 * TestSeeder 는 돌리는 날 기준 상대 날짜라 달의 첫 날(이번달 지난 날이 없다), 결제 표 마지막 행이 지난달인 날(1 ~ 3일),
 * 달의 끝 날, 새벽(오늘 수업 전), 밤에 돌려도 10 PT 상품과 결제 화면 값이 맞는지 본다.
 * 09 루틴과 운동 기록은 같은 날짜, 시각에 자정 직후(오늘 운동 시작을 40분 전으로 두면 어제가 되는 때)를 더해 본다.
 * 07 PT 예약은 Figma 주를 시더를 돌린 주로 옮겨 요일마다(월 3월 2일 ~ 일 3월 1일) 지난 칸과 오늘 칸이 달라서, 같은 날짜에 자정 직후와 일요일 밤(선릉점 일요일 가능시간이 지난 때)을 더해 본다.
 * 12 메시지는 오늘 대화(14:01 ~ 14:14, 대표 패널 14:14 ~ 14:33) 사이와 월요일 자정 직후(이지훈 마지막 완료 수업이 어제인 때)를 더해 본다.
 * 08 수업과 수업일지는 12 의 날짜, 시각에 오늘 끝난 김민수 수업 사이(진행 중 수업 시작이 그 뒤로 밀리는 때)와 목요일 오전(이지원 무료 체험 수업이 오늘 19:00 보다 앞인 때),
 * 수업 진행 중 화면 시각(19:48:20)을 더해 본다.
 * 05 상담 신청은 캘린더 Figma 칸을 시더를 돌린 주의 월요일, 목요일로 옮겨서 07 의 날짜, 시각(요일마다, 자정 직후, 일요일 밤)으로 본다. 2월 28일과 3월 1일은 내일이 공휴일(상담 휴무)이다.
 * 11 회원과 트레이너 관리는 이번 달(1일, 1 ~ 3일, 말일, 새해 첫 날)과 오늘 수업(새벽, 자정 직후, 밤)이 바뀌는 09 의 날짜, 시각으로 본다.
 * 13 소식도 이번 달, 지난 달 조회수(1일, 말일, 새해 첫 날)와 오늘 게시한 글(자정 직후)이 바뀌는 09 의 날짜, 시각으로 본다.
 * 14 문의는 대표 패널의 "30분 전" 문의가 어제가 되는 자정 직후와 달, 해가 바뀌는 09 의 날짜, 시각으로 본다.
 * 16 마이는 이지훈 완료 수업에 이번 주 이지원 무료 체험이 들어가는지(돌린 요일과 시각)와 한 달 전 같은 날(1일, 말일)이 바뀌는 09 의 날짜, 시각으로 본다.
 * 03 홈과 대시보드는 KPI 의 이번 기간과 비교 날(1일, 말일, 새해 첫 날의 한 달 앞), 오늘 수업의 완료 여부와 일지 작성 시각(새벽, 자정 직후, 오늘 수업 사이)이 바뀌는 08 의 날짜, 시각으로 본다
 */
class TestSeederDatesTest extends BaseTestCase
{
    use AssertsSeededBookingScreens, AssertsSeededConsultationScreens, AssertsSeededDashboardScreens, AssertsSeededInquiryScreens, AssertsSeededLessonScreens, AssertsSeededMessageScreens, AssertsSeededMypageScreens, AssertsSeededNoticeScreens, AssertsSeededPaymentScreens, AssertsSeededRoutineScreens, AssertsSeededTrainerScreens, AssertsSeededUserScreens;

    protected function setUp(): void
    {
        parent::setUp();

        $this->discardMediaConversions();
    }

    public static function seededAt(): array
    {
        return [
            '1일 새벽' => ['2026-03-01 00:30:00'],
            '1일 오전' => ['2026-03-01 08:30:00'],
            '1일 오후' => ['2026-03-01 15:00:00'],
            '2일 오전' => ['2026-03-02 09:00:00'],
            '2일 밤' => ['2026-03-02 23:30:00'],
            '3일 새벽' => ['2026-03-03 06:00:00'],
            '4일 오후' => ['2026-03-04 13:00:00'],
            '5일 오전' => ['2026-03-05 07:00:00'],
            '5일 오후' => ['2026-03-05 14:00:00'],
            '말일 밤' => ['2026-03-31 23:30:00'],
            '2월 28일 오전' => ['2026-02-28 10:59:00'],
            '2월 28일 오후' => ['2026-02-28 18:00:00'],
            '보름 새벽' => ['2026-05-20 06:00:00'],
            '새해 첫 날' => ['2027-01-01 00:10:00'],
        ];
    }

    public static function routineSeededAt(): array
    {
        return [
            ...self::seededAt(),
            '자정 직후' => ['2026-05-20 00:00:20'],
        ];
    }

    public static function messageSeededAt(): array
    {
        return [
            ...self::routineSeededAt(),
            '대화 사이' => ['2026-05-20 14:08:00'],
            '대표 대화 사이' => ['2026-05-20 14:25:00'],
            '월요일 자정 직후' => ['2026-05-18 00:00:20'],
        ];
    }

    public static function lessonSeededAt(): array
    {
        return [
            ...self::messageSeededAt(),
            '이수민 수업이 끝난 뒤' => ['2026-05-20 11:00:00'],
            '선릉점 수업이 끝난 뒤' => ['2026-05-20 06:30:00'],
            '목요일 오전' => ['2026-05-21 09:00:00'],
            '수업 진행 중' => ['2026-05-20 19:48:20'],
        ];
    }

    public static function bookingSeededAt(): array
    {
        return [
            ...self::routineSeededAt(),
            '일요일 밤' => ['2026-03-08 22:00:00'],
            '토요일 정오' => ['2026-03-07 12:00:00'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        // 운영 환경으로 판정되면 TestSeeder 를 건너뛴다 (SeedersTest 와 같다)
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertNothingCompletedFromNow();
        $this->assertKimMinsuTodaySchedule();
        $this->assertPaymentBoardFirstPage();
        $this->assertRecentPaymentCount(TestSeeder::RECENT_PAYMENT_COUNT);
        $this->assertKimMinsuSettlement();
        $this->assertPaymentBoardTicketsKeepUserStatuses();

        // 위 기간 버튼 처음 값(이번달 1일 ~ 오늘)의 지난달 대비 증감률 "+18.2% MoM"
        $owner = Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
        $this->actingAs($owner)->json('get', '/api/owner/payments/summary')->assertStatus(200)->assertJsonPath('data.sales_change_rate', TestSeeder::SALES_CHANGE_RATE);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 루틴_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertNoWorkoutFromNow();
        $this->assertLeeJihoonRoutineCards();
        $this->assertKimMinsuLeeJihoonRoutines();
        $this->assertLeeJihoonWorkoutScreen();
        $this->assertLeeJihoonYesterdayWorkouts();
        // 루틴 시작은 운동을 새로 만들어 마지막에 본다
        $this->assertLeeJihoonStartsOnlyTodayWorkout();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bookingSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertSeededBookingTimes();
        $this->assertNothingCompletedFromNow();
        $this->assertNoTrainerLessonOverlaps();
        $this->assertKimMinsuTodaySchedule();
        $this->assertKimMinsuWeekSchedule();
        $this->assertLeeJiwonTimetable();
        $this->assertLeeJihoonRequestCards();
        $this->assertLeeJihoonBookingOptions();
        $this->assertKimMinsuBookingRequests();
        // 수락, 반려는 신청을 바꿔 마지막에 본다
        $this->assertKimMinsuRespondsToSeededRequests();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bookingSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 상담_신청_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertSeededConsultationTimes();
        $this->assertGangnamConsultationCounts();
        $this->assertConsultationDashboardRows();
        $this->assertConsultationCalendarThisWeek();
        // 회원 신청, 대표 수락과 반려는 상담을 바꿔 마지막에 본다
        $this->assertLeeJihoonConsultationTimes();
        $this->assertOwnerRespondsToSeededConsultations();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_프로필과_리뷰_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertNothingCompletedFromNow();
        $this->assertNoTrainerLessonOverlaps();
        $this->assertSeededReviewTimes();
        $this->assertReviewFillerTicketsKeepOtherScreens();
        $this->assertTrainerUsersLinkedBeforeFirstLesson();
        $this->assertKimMinsuSettlement();
        $this->assertKimMinsuWeekSchedule();
        $this->assertPaymentBoardTicketsKeepUserStatuses();
        $this->assertSeededTrainerCards();
        $this->assertSeededKimMinsuProfile();
        $this->assertSeededKimMinsuRecentReviews();
        $this->assertSeededKimMinsuReviewSummary();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('messageSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 메시지_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertSeededMessageTimes();
        $this->assertSeededReviewTimes();
        $this->assertLeeJihoonConversations();
        $this->assertKimMinsuConversations();
        $this->assertLeeJihoonKimMinsuMessages();
        $this->assertParkJiyoungBlocks();
        // 대표 열기는 같은 대화를 돌려준다
        $this->assertParkSeoyeonOwnerMessages();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너_관리_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertRecordsAfterJoinedOn();
        $this->assertTrainerUsersLinkedBeforeFirstLesson();
        $this->assertKimMinsuUserList();
        $this->assertLeeJihoonUserDetail();
        $this->assertGangnamUserBoard();
        $this->assertGangnamTrainerBoard();
        $this->assertRecentPaymentCount(TestSeeder::RECENT_PAYMENT_COUNT);
        $this->assertPaymentBoardFirstPage();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 소식_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertSeededNoticeTimes();
        $this->assertGangnamNoticeBoard();
        $this->assertGangnamNoticeSummary();
        $this->assertLeeJihoonNews();
        $this->assertKimMinsuNews();
        $this->assertSeededNoticeNotifications();
        // 예약 작업은 알림을 만들 수 있어 마지막에 본다
        $this->assertSeededNoticesNotPushedAgain();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 문의_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertSeededInquiryTimes();
        $this->assertLeeJihoonInquiryHistory();
        $this->assertLeeJihoonInquiryCenters();
        $this->assertGangnamInquiryPanel();
        // 답변은 문의를 바꿔 마지막에 본다
        $this->assertOwnerAnswersSeededInquiry();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routineSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 마이_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertLeeJihoonMypage();
        $this->assertLeeJihoonPastPtTicket();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lessonSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 홈과_대시보드_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertDashboardRecordsBeforeNow();
        $this->assertNothingCompletedFromNow();
        $this->assertNoTrainerLessonOverlaps();
        $this->assertNoLessonRecordFromNow();
        $this->assertTrainerUsersLinkedBeforeFirstLesson();
        $this->assertRecordsAfterJoinedOn();
        $this->assertGangnamDashboardKpis();
        $this->assertGangnamLessonJournals();
        $this->assertGangnamUserBoardWithAppUsers();
        $this->assertKimMinsuHomeSummary();
        $this->assertSeededJournalNotifications();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lessonSeededAt')]
    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_화면_값이_시더를_돌린_날짜와_시각에_상관없이_맞다(string $seededAt)
    {
        $this->travelTo(Carbon::parse($seededAt));
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertNothingCompletedFromNow();
        $this->assertNoTrainerLessonOverlaps();
        $this->assertNoLessonRecordFromNow();
        $this->assertNoWorkoutFromNow();
        $this->assertTrainerUsersLinkedBeforeFirstLesson();
        $this->assertKimMinsuTodaySchedule();
        $this->assertKimMinsuAllSchedule();
        $this->assertSeolleungLessonOutsideAvailabilities();
        $this->assertLeeJihoonLessonInProgress();
        $this->assertLeeJihoonLessonDrafts();
        $this->assertLeeJihoonMyPt();
        $this->assertLeeJihoonJournal();
        $this->assertLeeJihoonPtHistory();
        $this->assertSeededJournalNotifications();
        $this->assertSeededReviewTimes();
        $this->assertSeededMessageTimes();
    }
}
