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
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertNothingCompletedFromNow();
        $this->assertKimMinsuTodaySchedule();
        $this->assertPaymentBoardFirstPage();
        $this->assertRecentPaymentCount(TestSeeder::RECENT_PAYMENT_COUNT);
        $this->assertKimMinsuSettlement();
        $this->assertPaymentBoardTicketsKeepUserStatuses();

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
