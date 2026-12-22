<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\UserStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\WithdrawReason;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RealSeeder;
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
 * DatabaseSeeder(RealSeeder + TestSeeder)가 빈 DB 에서 오류 없이 돌고 화면 예시 값이 들어가는지 본다
 */
class SeedersTest extends BaseTestCase
{
    use AssertsSeededBookingScreens, AssertsSeededConsultationScreens, AssertsSeededDashboardScreens, AssertsSeededInquiryScreens, AssertsSeededLessonScreens, AssertsSeededMessageScreens, AssertsSeededMypageScreens, AssertsSeededNoticeScreens, AssertsSeededPaymentScreens, AssertsSeededRoutineScreens, AssertsSeededTrainerScreens, AssertsSeededUserScreens;

    protected function setUp(): void
    {
        parent::setUp();

        // 운영 환경으로 판정되면 TestSeeder 를 건너뛴다. 로컬 env 파일 값과 상관없이 개발 환경으로 둔다
        config(['app.client_url' => 'http://localhost:3000']);
        $this->discardMediaConversions();

        /*
         * 시더는 지금 기준 상대 시각으로 넣고 단언은 지금으로 그 값을 다시 계산한다 (진행 중 수업 시작, 임시저장 시각, 오늘 대화 시각, 오늘과 어제 날짜).
         * 시드하는 동안 초, 분, 날짜가 넘어가면 둘이 달라져 깨지므로 시드하기 전에 지금을 초 단위로 멈춘다 (TestSeederDatesTest 는 travelTo 로 멈춘다)
         */
        $this->freezeSecond();
        $this->seed(DatabaseSeeder::class);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자와_공휴일이_들어간다()
    {
        // 관리자는 admins 에 들어가고 관리자 로그인으로 들어온다. 이메일이 있는 다른 계정 표(owners)에는 없다
        $this->assertTrue(Admin::query()->where('email', 'admin@naver.com')->where('name', '관리자')->exists());
        $this->assertFalse(Owner::query()->where('email', 'admin@naver.com')->exists());
        $this->adminLogin('admin@naver.com', 'admin@naver.com')->assertStatus(200)->assertJsonPath('data.admin.email', 'admin@naver.com');
        $this->assertEquals(count(RealSeeder::HOLIDAYS), Holiday::query()->count());

        // 노동절, 제헌절과 토요일에 겹친 대체공휴일 (정해야할것 00-18)
        foreach (['2026-05-01', '2026-07-17', '2027-05-01', '2027-05-03', '2027-07-17', '2027-07-19'] as $date) {
            $this->assertTrue(Holiday::query()->where('date', $date)->exists(), $date);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_박지훈의_센터와_트레이너_김민수가_들어간다()
    {
        $gangnam = Center::query()->where('code', 'KS482')->firstOrFail();

        $this->assertEquals('스트롱핏 강남점', $gangnam->name);
        $this->assertEquals('01023456789', $gangnam->owner->contact);
        $this->assertEquals($gangnam->id, $gangnam->owner->center_id);
        $this->assertEquals(16, $gangnam->hours()->count());
        $this->assertEquals(2, $gangnam->owner->ownedCenters()->count());

        // 대표는 owners 에 들어가고 헬스장 코드 KS482 와 owner@naver.com 비밀번호로 대표 웹에 로그인한다. 상태 유지를 끄면 1일, 켜면 30일 토큰이다
        $this->assertInstanceOf(Owner::class, $gangnam->owner);
        $this->assertEquals('owner@naver.com', $gangnam->owner->email);

        foreach ([0 => 1440, 1 => (int) config('jwt.ttl')] as $keepLogin => $ttlMinutes) {
            $token = $this->forgetLogin()
                ->json('post', '/api/owner/sign-in', ['code' => 'KS482', 'password' => 'owner@naver.com', 'keep_login' => $keepLogin])
                ->assertStatus(200)
                ->assertJsonPath('data.owner.id', $gangnam->owner_id)
                ->assertJsonPath('data.owner.center.code', 'KS482')
                ->json('data.token');

            $this->assertEquals($ttlMinutes, $this->getTokenTtlMinutes($token));
        }
        $this->assertEquals(43200, config('jwt.ttl'));

        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
        $this->assertEquals('김민수', $kimMinsu->name);
        $this->assertEquals($gangnam->id, $kimMinsu->center_id);
        $this->assertEquals(2, $kimMinsu->centerTrainers()->where('status', CenterTrainerStatus::ACTIVE)->count());

        // 퇴사한 트레이너는 지금 센터가 없다
        $resigned = $gangnam->centerTrainers()->where('status', CenterTrainerStatus::RESIGNED)->firstOrFail()->trainer;
        $this->assertNull($resigned->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 강남점_편의시설과_센터_선택_목록의_거리가_화면_값과_같다()
    {
        $gangnam = Center::query()->where('code', 'KS482')->firstOrFail();
        $this->assertEquals(TestSeeder::GANGNAM_FACILITIES, $gangnam->facilities()->pluck('name')->all());
        $this->assertEquals(0, Center::query()->where('name', '스트롱핏 역삼점')->firstOrFail()->facilities()->count());

        // 센터 선택 카드 0.4km, 1.1km, 1.8km, 2.3km 와 좌표가 없는 센터
        $distances = Center::query()
            ->whereIn('name', array_keys(TestSeeder::NEARBY_CENTER_LONGITUDES))
            ->get()
            ->mapWithKeys(fn (Center $center) => [$center->name => $center->distanceFrom(TestSeeder::GANGNAM_STATION_LATITUDE, TestSeeder::GANGNAM_STATION_LONGITUDE)]);

        $this->assertEquals(['스트롱핏 강남점' => 0.4, '바디핏 역삼' => 1.1, '코어짐 선릉' => 1.8, 'PT스튜디오 25' => 2.3], $distances->all());
        $this->assertTrue(Center::query()->whereNull('latitude')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_회원권과_PT_이용권이_화면_값과_같다()
    {
        $leeJihoon = CenterUser::query()->where('name', '이지훈')->firstOrFail();

        $this->assertEquals(112, $leeJihoon->currentMembership->getRemainingDays());
        $this->assertEquals('여름맞이 특가 PT 30회권', $leeJihoon->currentPtTicket->name);
        $this->assertEquals(18, $leeJihoon->currentPtTicket->getRemainingCount());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준과_트레이너_기준_상태가_하나_이상씩_들어간다()
    {
        foreach ([UserStatus::ACTIVE, UserStatus::EXPIRING, UserStatus::EXPIRED, UserStatus::DORMANT] as $status) {
            $this->assertTrue(CenterUser::query()->whereUserStatus($status)->exists(), $status);
        }

        $this->assertTrue(TrainerUser::query()->whereUserStatus(UserStatus::NEW)->exists());

        // 이용권 없이 회원권만으로 만료 임박인 회원
        $kimMinji = CenterUser::query()->where('name', '김민지')->firstOrFail();
        $this->assertEquals(0, $kimMinji->ptTickets()->count());
        $this->assertEquals(UserStatus::EXPIRING, $kimMinji->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 체크인_화면과_대표_웹_방문_수의_출석이_들어간다()
    {
        $centerUserOf = fn (string $name) => CenterUser::query()->where('name', $name)->firstOrFail();

        // 이지훈: 최근 7번이 1 ~ 7일 전 매일이다 (그 앞은 16 마이 값을 맞추는 출석, AssertsSeededMypageScreens). 3일 전은 최근 출석 첫 행 19:42 ~ 21:08 (86분)
        $leeJihoon = $centerUserOf('이지훈');
        $this->assertEquals(
            collect(range(1, 7))->map(fn (int $daysAgo) => today()->subDays($daysAgo)->toDateString())->all(),
            $leeJihoon->checkIns()->orderByDesc('checked_in_on')->take(7)->pluck('checked_in_on')->all()
        );
        $threeDaysAgo = $leeJihoon->checkIns()->where('checked_in_on', today()->subDays(3)->toDateString())->sole();
        $this->assertEquals('19:42', Carbon::parse($threeDaysAgo->checked_in_at)->format('H:i'));
        $this->assertEquals(86, $threeDaysAgo->getDurationMinutes());

        // 박지영: 오늘 입장하고 퇴장하지 않았다
        $parkJiyoung = $centerUserOf('박지영')->checkIns()->sole();
        $this->assertEquals(today()->toDateString(), $parkJiyoung->checked_in_on);
        $this->assertNull($parkJiyoung->getDurationMinutes());

        // 대표 웹 방문 수 20회(마지막 어제 19:00), 40회(마지막 오늘)
        $jungTaewoo = $centerUserOf('정태우');
        $this->assertEquals(20, $jungTaewoo->checkIns()->count());
        $this->assertEquals(today()->subDay()->setTime(19, 0)->format('Y-m-d H:i:s'), $jungTaewoo->checkIns()->max('checked_in_at'));
        $this->assertEquals(40, $centerUserOf('유다인')->checkIns()->count());
        $this->assertEquals(today()->toDateString(), $centerUserOf('유다인')->checkIns()->max('checked_in_on'));

        // 휴면 예시는 마지막 출석이 15일 전이다. 출석이 있는 이지훈은 휴면이 아니다
        $this->assertEquals(UserStatus::DORMANT, $centerUserOf('조현우')->getUserStatus());
        $this->assertEquals(today()->subDays(15)->toDateString(), $centerUserOf('조현우')->getLastVisitedOn()->toDateString());
        $this->assertEquals(UserStatus::ACTIVE, $leeJihoon->getUserStatus());

        // 앱과 이어지지 않은 회원은 출석이 없다
        $this->assertEquals(0, $centerUserOf('송예진')->checkIns()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 환불한_결제는_결제_뒤에_환불한_시각을_가진다()
    {
        $refunded = Payment::query()->where('status', PaymentStatus::REFUNDED)->firstOrFail();

        $this->assertTrue(Carbon::parse($refunded->refunded_at)->gt(Carbon::parse($refunded->paid_at)));
        $this->assertEquals($refunded->refunded_at, $refunded->ptTicket->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_이번달_PT_현황이_화면_값과_같다()
    {
        // 총 PT 68회, 결제 12건, 예상 정산 6,120,000 (68회 x 회당 90,000). 1일은 수업, 1 ~ 3일은 결제가 모자란다 (AssertsSeededPaymentScreens)
        $this->assertKimMinsuSettlement();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_내역_표_첫_페이지가_화면_8행_그대로다()
    {
        $this->assertPaymentBoardFirstPage();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_오늘_일정이_홈_화면_행_그대로다()
    {
        $this->assertKimMinsuTodaySchedule();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 완료_수업과_결제는_시더를_돌린_시각보다_앞이다()
    {
        $this->assertNothingCompletedFromNow();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 강남점_결제_내역_최근_7일이_47건이고_현금_계좌이체_회원권_결제가_있다()
    {
        $this->assertRecentPaymentCount(TestSeeder::RECENT_PAYMENT_COUNT);

        $recentPayments = Payment::query()
            ->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)
            ->paidWithin(today()->subDays(6)->toDateString(), today()->toDateString());

        $this->assertTrue($recentPayments->clone()->where('method', PaymentMethod::CASH)->exists());
        $this->assertTrue($recentPayments->clone()->where('method', PaymentMethod::TRANSFER)->exists());
        $this->assertTrue($recentPayments->clone()->whereNotNull('membership_id')->exists());

        // 표 행 값: 한지원 1회 PT 120,000 (김민수), 송예진 회원권 89,000
        $hanJiwon = Payment::query()->whereHas('centerUser', fn ($query) => $query->where('name', '한지원'))->where('product_name', '1회 PT')->sole();
        $this->assertEquals([120000, '김민수', 1], [$hanJiwon->amount, $hanJiwon->trainer->name, $hanJiwon->ptTicket->lesson_count]);
        $songYejin = Payment::query()->whereHas('centerUser', fn ($query) => $query->where('name', '송예진'))->sole();
        $this->assertEquals([89000, null, today()->subDays(3)->setTime(10, 0)->format('Y-m-d H:i:s')], [$songYejin->amount, $songYejin->trainer_id, $songYejin->paid_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_내역의_1회_PT_이용권은_대표_회원_표_상태와_진행_횟수를_바꾸지_않는다()
    {
        $this->assertPaymentBoardTicketsKeepUserStatuses();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈과_트레이너_김민수의_알림이_화면_칩_개수와_같다()
    {
        $leeJihoon = User::query()->findOrFail(CenterUser::query()->where('name', '이지훈')->firstOrFail()->user_id);
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();

        // 전체 4, PT 2, 공지사항 2, 이벤트 0. 31일 전 알림은 세지 않는다 (오늘 개수는 시더를 돌린 시각에 따라 달라 보지 않는다)
        // 알림은 계정(회원 user, 트레이너 trainer)마다 센다. 둘의 id 가 같아도 섞이지 않는다
        foreach ([$leeJihoon, $kimMinsu] as $account) {
            $counts = Notification::getCounts($account, null);

            $this->assertEquals(4, $counts['total_count'], $account->name);
            $this->assertEquals([NotificationCategory::PT => 2, NotificationCategory::NOTICE => 2, NotificationCategory::EVENT => 0], $counts['category_counts'], $account->name);
            $this->assertEquals(2, $counts['unread_count'], $account->name);
            $this->assertEquals(4, $account->notifications()->recent()->count(), $account->name);
        }

        // 수업 30분 전 알림은 오늘 19:00 이지훈 수업을 가리킨다
        $lessonReminder = $leeJihoon->notifications()->where('type', NotificationType::LESSON_REMINDER)->sole();
        $this->assertEquals('김민수 트레이너', $lessonReminder->title);
        $this->assertEquals('19:00', Carbon::parse($lessonReminder->notifiable->scheduled_started_at)->format('H:i'));
        $this->assertEquals(5, $leeJihoon->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 공지를_끈_회원과_푸시를_끈_회원이_들어간다()
    {
        $userOf = fn (string $name) => User::query()->findOrFail(CenterUser::query()->where('name', $name)->firstOrFail()->user_id);

        $this->assertEquals(0, $userOf('박지영')->notificationSettings()->where('type', NotificationSettingType::NEWS)->sole()->is_enabled);
        $this->assertEquals(0, $userOf('김민지')->notificationSettings()->where('type', NotificationSettingType::PUSH)->sole()->is_enabled);
        // 이지훈은 화면 처음 값 그대로다 (행 없음, 프로모션 꺼짐)
        $this->assertEquals(0, $userOf('이지훈')->notificationSettings()->count());
        $this->assertNull($userOf('이지훈')->marketing_agreed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운동_라이브러리에_화면_예시_운동이_운동추가_순서대로_들어간다()
    {
        // RealSeeder 운동 다음에 08 수업일지 예시의 상체 운동(TestSeeder, 운영 전에 관리자가 등록할 운동)이 이어진다
        $exercises = Exercise::query()->ordered()->get();
        $realExercises = $exercises->take(count(RealSeeder::EXERCISES));

        $this->assertEquals([...collect(RealSeeder::EXERCISES)->pluck('name'), ...collect(TestSeeder::UPPER_BODY_EXERCISES)->pluck('name')], $exercises->pluck('name')->all());
        $this->assertEquals(range(1, count(RealSeeder::EXERCISES) + count(TestSeeder::UPPER_BODY_EXERCISES)), $exercises->pluck('order')->all());
        // 수업일지의 루마니안 데드리프트는 기구가 없다
        $this->assertNull($realExercises->last()->equipment);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 강남점_보유_기구만_상체_운동_셋이_빠지고_다른_센터는_운동을_모두_가진다()
    {
        // 강남점에서 일하는 김민수의 운동추가와 기구 라이브러리 (정해야할것 09-A)
        $exerciseNames = Exercise::query()->ordered()->pluck('name');
        $missingNames = ['바벨컬', '체스트프레스', '딥스'];
        $kimMinsu = Trainer::query()->where('name', '김민수')->firstOrFail();
        $namesOf = fn (string $uri) => collect($this->actingAs($kimMinsu)->json('get', $uri, ['per_page' => 100])->assertStatus(200)->json('data'))->pluck('name')->all();

        $this->assertEquals($exerciseNames->diff($missingNames)->values()->all(), $namesOf('/api/trainer/exercises'));
        $libraryExercises = collect($this->actingAs($kimMinsu)->json('get', '/api/trainer/library-exercises', ['per_page' => 100])->assertStatus(200)->json('data'));
        $this->assertEquals($missingNames, $libraryExercises->where('is_owned', 0)->pluck('name')->values()->all());
        $this->assertCount($exerciseNames->count(), $libraryExercises);

        Center::query()->where('code', '!=', 'KS482')->get()->each(
            fn (Center $center) => $this->assertEquals($exerciseNames->all(), $center->exercises()->ordered()->pluck('name')->all())
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_루틴확인_카드가_화면_값과_같다()
    {
        $this->assertLeeJihoonRoutineCards();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_이지훈_루틴에_임시저장이_있고_박정호가_쓴_루틴은_없다()
    {
        $this->assertKimMinsuLeeJihoonRoutines();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_루틴_진행이_화면_값과_같다()
    {
        $this->assertLeeJihoonWorkoutScreen();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_어제_끝낸_운동과_끝내지_않은_운동이_들어간다()
    {
        $this->assertLeeJihoonYesterdayWorkouts();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 루틴과_운동_기록은_시더를_돌린_시각보다_앞이다()
    {
        $this->assertNoWorkoutFromNow();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈은_오늘_시작한_루틴만_이어서_한다()
    {
        $this->assertLeeJihoonStartsOnlyTodayWorkout();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_신청_시각은_시더를_돌린_시각보다_앞이고_대기_신청은_지금_이후다()
    {
        $this->assertSeededBookingTimes();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_트레이너의_수업은_시간이_겹치지_않는다()
    {
        $this->assertNoTrainerLessonOverlaps();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_이번_주_일정이_화면_칸과_같다()
    {
        $this->assertKimMinsuWeekSchedule();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_보는_트레이너_이지원_시간표가_화면_칸과_같다()
    {
        $this->assertLeeJiwonTimetable();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_신청내역과_예약_옵션이_화면_값과_같다()
    {
        $this->assertLeeJihoonRequestCards();
        $this->assertLeeJihoonBookingOptions();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_PT_예약_신청_목록이_화면_값과_같고_수락할_수_있다()
    {
        $this->assertKimMinsuBookingRequests();
        $this->assertKimMinsuRespondsToSeededRequests();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_상담_신청_분류_탭_건수와_대시보드_카드_행이_화면_값과_같다()
    {
        $this->assertGangnamConsultationCounts();
        $this->assertConsultationDashboardRows();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_상담_신청_캘린더_이번_주에_화면_칸이_있다()
    {
        $this->assertConsultationCalendarThisWeek();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 상담_신청_시각은_시더를_돌린_시각보다_앞이고_같은_시에_겹치지_않는다()
    {
        $this->assertSeededConsultationTimes();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈은_반려된_시를_다시_고를_수_있고_바로_상담을_신청할_수_있다()
    {
        $this->assertLeeJihoonConsultationTimes();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_시더의_미응답_상담을_처리하고_역삼점의_지난_상담과_탈퇴한_회원의_상담을_본다()
    {
        $this->assertOwnerRespondsToSeededConsultations();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_회원과_센터를_고르지_않은_회원이_들어간다()
    {
        // 3일 전 탈퇴는 PT 가격 사유, 10일 전 탈퇴는 사유를 고르지 않았다 (16)
        $this->assertTrue(User::onlyTrashed()->where('contact', '01000000010')->where('withdraw_reason', WithdrawReason::PRICE)->exists());
        $this->assertTrue(User::onlyTrashed()->where('contact', '01000000040')->whereNull('withdraw_reason')->exists());

        // 탈퇴 뒤 7일 안인 3일 전 탈퇴는 로그인하면 계정복구 모달로, 7일이 지난 10일 전 탈퇴는 가입정보없음 모달 뒤 새 가입으로 간다 (01)
        $signInResponses = collect(['01000000010' => 'withdrawn', '01000000040' => 'not_registered'])
            ->map(function (string $signInResult, string $contact) {
                $this->logout()->verifyContact($contact);

                return $this->json('post', '/api/sign-in', ['contact' => $contact])->assertStatus(200)->assertJsonPath('data.result', $signInResult);
            });

        // 계정복구 모달 카드: 닉네임, 탈퇴보다 앞인 가입일(강남점 명부 행이 앱과 이어진 때), 지금 센터(강남점 명부 행의 센터) (01)
        $withdrawnUser = $signInResponses['01000000010']->json('data.withdrawn_user');
        $gangnamRow = CenterUser::withTrashed()->where('user_id', User::onlyTrashed()->where('contact', '01000000010')->sole()->id)->whereRelation('center', 'name', '스트롱핏 강남점')->sole();
        $this->assertEquals(['윤하준', '하준', '스트롱핏 강남점'], [$withdrawnUser['name'], $withdrawnUser['nickname'], $withdrawnUser['center_name']]);
        $this->assertEquals(Carbon::parse($gangnamRow->linked_at)->toDateTimeString(), $withdrawnUser['created_at']);
        $this->assertTrue(Carbon::parse($withdrawnUser['created_at'])->lt(Carbon::parse($signInResponses['01000000010']->json('data.deleted_at'))));
        $this->assertNull(User::query()->where('contact', '01000000002')->firstOrFail()->center_id);
        $this->assertTrue(CenterUser::query()->where('name', '송예진')->where('contact', '01055663344')->whereNull('user_id')->exists());

        // 가입 연결을 확인할 번호라 같은 번호의 계정이 없다
        $this->assertFalse(User::withTrashed()->where('contact', '01055663344')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_전체_탐색_카드와_김민수_프로필이_화면_값과_같다()
    {
        $this->assertSeededTrainerCards();
        $this->assertSeededKimMinsuProfile();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 김민수가_받은_리뷰가_화면_값과_같고_수업마다_하나다()
    {
        $this->assertSeededKimMinsuRecentReviews();
        $this->assertSeededKimMinsuReviewSummary();
        $this->assertSeededReviewTimes();
        $this->assertReviewFillerTicketsKeepOtherScreens();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너와_회원은_첫_수업_전에_이어져_있다()
    {
        $this->assertTrainerUsersLinkedBeforeFirstLesson();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈과_트레이너_김민수의_대화_목록이_화면_행_그대로다()
    {
        $this->assertLeeJihoonConversations();
        $this->assertKimMinsuConversations();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이지훈과_김민수_대화와_대표_회원_메시지_패널이_화면_값과_같다()
    {
        $this->assertLeeJihoonKimMinsuMessages();
        $this->assertParkSeoyeonOwnerMessages();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 박지영의_채팅_설정에_차단한_트레이너_2명이_있다()
    {
        $this->assertParkJiyoungBlocks();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 메시지와_차단은_시더를_돌린_시각보다_앞이다()
    {
        $this->assertSeededMessageTimes();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_오늘_전체_일정이_화면_행_그대로이고_취소와_다른_센터_수업은_빠진다()
    {
        $this->assertKimMinsuAllSchedule();
        // 빠지는 확인용 선릉점 수업이 07 시간표의 김민수 가능 칸을 막지 않는다
        $this->assertSeolleungLessonOutsideAvailabilities();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 오늘_19시_이지훈_수업이_진행_중이고_임시저장_내역이_화면_값과_같다()
    {
        $this->assertLeeJihoonLessonInProgress();
        $this->assertLeeJihoonLessonDrafts();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_마이피티와_수업일지확인이_화면_값과_같다()
    {
        $this->assertLeeJihoonMyPt();
        $this->assertLeeJihoonJournal();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_이지훈_PT_내역_총_볼륨이_화면_값과_같다()
    {
        $this->assertLeeJihoonPtHistory();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업일지_알림은_알림보다_앞서_쓴_일지와_쓰지_않은_수업을_가리킨다()
    {
        $this->assertSeededJournalNotifications();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업과_수업일지_기록은_시더를_돌린_시각보다_앞이고_한_트레이너의_실제_수업_시각은_겹치지_않는다()
    {
        $this->assertNoLessonRecordFromNow();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_회원_목록과_이지훈_회원_상세가_화면_값과_같다()
    {
        $this->assertKimMinsuUserList();
        $this->assertLeeJihoonUserDetail();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_회원_관리와_트레이너_관리의_숫자_카드와_표가_화면_값과_같다()
    {
        $this->assertGangnamUserBoard();
        $this->assertGangnamTrainerBoard();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원의_회원권과_이용권과_결제와_연결과_수업은_가입일_뒤다()
    {
        $this->assertRecordsAfterJoinedOn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_공지_이벤트_표와_숫자_카드가_화면_값과_같다()
    {
        $this->assertGangnamNoticeBoard();
        $this->assertGangnamNoticeSummary();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_소식과_트레이너_김민수의_헬스장_소식이_화면_값과_같다()
    {
        $this->assertLeeJihoonNews();
        $this->assertKimMinsuNews();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 공지_알림은_공지_시더의_글을_가리키고_예약_작업이_다시_보내지_않는다()
    {
        $this->assertSeededNoticeTimes();
        $this->assertSeededNoticeNotifications();
        $this->assertSeededNoticesNotPushedAgain();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_문의내역과_문의할_헬스장_목록이_화면_값과_같다()
    {
        $this->assertLeeJihoonInquiryHistory();
        $this->assertLeeJihoonInquiryCenters();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_문의_패널과_대시보드_문의_카드가_화면_값과_같고_답변할_수_있다()
    {
        $this->assertGangnamInquiryPanel();
        $this->assertOwnerAnswersSeededInquiry();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 문의_시각은_시더를_돌린_시각보다_앞이고_문의한_명부_행의_가입일_뒤다()
    {
        $this->assertSeededInquiryTimes();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_이지훈의_마이_숫자_칸이_화면_값과_같고_지난_이용권은_다른_화면을_바꾸지_않는다()
    {
        $this->assertLeeJihoonMypage();
        $this->assertLeeJihoonPastPtTicket();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_대시보드_KPI와_수업_일지가_화면_값과_같다()
    {
        $this->assertGangnamDashboardKpis();
        $this->assertGangnamLessonJournals();
        $this->assertGangnamUserBoardWithAppUsers();
        $this->assertDashboardRecordsBeforeNow();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_김민수의_홈_문의_카드가_읽지_않은_대화_하나다()
    {
        $this->assertKimMinsuHomeSummary();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조회수용_계정은_센터_회원과_트레이너에_들지_않는다()
    {
        // 조회수용 계정은 명부 행, 소속, 지금 센터가 없다 (관리자 회원, 트레이너 목록에만 나온다).
        // 회원 수는 하루 조회가 가장 많은 날만큼이다 (오늘 게시한 정기점검 안내의 오늘 조회 842)
        $viewerUsers = User::query()->where('name', 'like', '소식 조회 회원 %');
        $viewerTrainers = Trainer::query()->where('name', 'like', '소식 조회 트레이너 %');

        $this->assertEquals(TestSeeder::NOTICE_BOARD_VIEW_COUNTS['5월 시설 정기점검 안내 (러닝머신 교체)'], $viewerUsers->clone()->count());
        $this->assertEquals(0, $viewerUsers->clone()->whereNotNull('center_id')->count());
        $this->assertEquals(0, CenterUser::query()->whereIn('user_id', $viewerUsers->clone()->select('id'))->count());
        $this->assertGreaterThan(0, $viewerTrainers->clone()->count());
        $this->assertEquals(0, $viewerTrainers->clone()->whereNotNull('center_id')->count());
        $this->assertEquals(0, CenterTrainer::query()->whereIn('trainer_id', $viewerTrainers->clone()->select('id'))->count());
    }
}
