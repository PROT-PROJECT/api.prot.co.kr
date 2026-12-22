<?php

namespace Tests\Concerns;

use App\Enums\LessonStatus;
use App\Enums\UserStatus;
use App\Enums\PaymentStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

/*
 * TestSeeder 가 만든 10 PT 상품과 결제 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 첫 날, 끝 날, 새벽, 밤)가 같이 쓴다.
 * 시더 날짜는 돌리는 날 기준 상대 날짜라 날짜, 시각에 따라 깨지는 것을 같은 단언으로 확인한다
 */
trait AssertsSeededPaymentScreens
{
    // 결제 내역 표 첫 페이지 8행 (PaymentBoard). 최근 7일 버튼과 기간 없이 연 표 모두 같다
    protected function assertPaymentBoardFirstPage(): void
    {
        $owner = Center::query()->where('code', 'KS482')->firstOrFail()->owner;

        foreach ([['started_at' => today()->subDays(6)->toDateString(), 'ended_at' => today()->toDateString()], []] as $period) {
            $rows = collect($this->actingAs($owner)->json('get', '/api/owner/payments', [...$period, 'per_page' => 8])->assertStatus(200)->json('data'));

            $this->assertEquals(['유다인', '문지호', '박서연', '정태우', '조현우', '한지원', '임수아', '송예진'], $rows->pluck('center_user.name')->all());
            $this->assertEquals(['박정호', '정도윤', '김민수', '이서연', '최유리', '김민수', '박정호', null], $rows->pluck('trainer.name')->all());
            $this->assertEquals([2640000, 1380000, 2640000, 1380000, 720000, 120000, 1380000, 89000], $rows->pluck('amount')->all());
            $this->assertEquals(PaymentStatus::REFUNDED, $rows[3]['status']);
        }
    }

    // 결제 내역 표 최근 7일 건수 ("1 - 8 / 47 건")
    protected function assertRecentPaymentCount(int $expectedCount): void
    {
        $owner = Center::query()->where('code', 'KS482')->firstOrFail()->owner;

        $this->actingAs($owner)
            ->json('get', '/api/owner/payments', ['started_at' => today()->subDays(6)->toDateString(), 'ended_at' => today()->toDateString(), 'per_page' => 8])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', $expectedCount);
    }

    // 완료 수업, 결제, 환불은 모두 시더를 돌린 시각보다 앞이다
    protected function assertNothingCompletedFromNow(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $futureCompletedLessons = Lesson::query()
            ->where('status', LessonStatus::COMPLETED)
            ->where(fn ($query) => $query->where('scheduled_started_at', '>=', $now)->orWhere('started_at', '>=', $now)->orWhere('ended_at', '>=', $now))
            ->count();
        $this->assertEquals(0, $futureCompletedLessons);

        $this->assertEquals(0, Payment::query()->where(fn ($query) => $query->where('paid_at', '>=', $now)->orWhere('refunded_at', '>=', $now))->count());
        $this->assertEquals(0, PtTicket::withTrashed()->where('refunded_at', '>=', $now)->count());
    }

    /*
     * 김민수 오늘 일정은 트레이너 홈 오늘의 일정, 전체 일정 행 그대로다 (정산을 채우는 수업이 오늘에 생기지 않는다).
     * 두 화면처럼 지금 센터(강남점)의 취소하지 않은 수업을 본다. 08 이 둔 오늘 취소 수업과 짐무드 선릉점 수업은 빠진다
     */
    protected function assertKimMinsuTodaySchedule(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();

        $todayLessons = Lesson::query()
            ->with('centerUser')
            ->where('trainer_id', $kimMinsu->id)
            ->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->whereBetween('scheduled_started_at', [today()->format('Y-m-d H:i:s'), today()->endOfDay()->format('Y-m-d H:i:s')])
            ->orderBy('scheduled_started_at')
            ->get();

        $this->assertEquals(
            TestSeeder::KIM_MINSU_TODAY_LESSONS,
            $todayLessons->mapWithKeys(fn (Lesson $lesson) => [Carbon::parse($lesson->scheduled_started_at)->format('H:i') => $lesson->centerUser->name])->all()
        );
    }

    /*
     * 이번달 PT 현황 (김민수). 모든 정산 수업이 회당 90,000 원이다.
     * 정산 채우기 수업을 둘 날(이번달의 이번 주 앞 날)이 4일 이상이면 총 PT 68회다. 한 트레이너 수업이 겹치지 않게 하루 18칸에 두어 3일 이하이면 넣을 수 있는 만큼만 들어간다.
     * 표 마지막 행(사흘 전 10:00)보다 앞인 이번달 시각이 있으면(4일부터) 결제 12건이고 이지훈 90,000 원 3건이 있다
     */
    protected function assertKimMinsuSettlement(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();

        $settlement = $this->actingAs($kimMinsu)->json('get', '/api/trainer/settlement')->assertStatus(200)->json('data');
        $payments = collect($this->json('get', '/api/trainer/payments')->assertStatus(200)->json('data'));

        $this->assertEquals($settlement['lesson_count'] * 90000, $settlement['settlement_amount']);
        $this->assertCount($settlement['payment_count'], $payments);

        if (count(TestSeeder::getSettlementLessonDates()) >= 4) {
            $this->assertEquals(68, $settlement['lesson_count']);
            $this->assertEquals(6120000, $settlement['settlement_amount']);
        } else {
            $this->assertLessThan(68, $settlement['lesson_count']);
        }

        if (today()->day >= 4) {
            $this->assertEquals(12, $settlement['payment_count']);
            $this->assertEquals(3, $payments->where('center_user.name', '이지훈')->where('amount', 90000)->count());
        }
    }

    // 결제 표의 1회 PT 이용권이 대표 회원 표 상태와 지금 이용권 진행 횟수를 바꾸지 않는다
    protected function assertPaymentBoardTicketsKeepUserStatuses(): void
    {
        $centerUserOf = fn (string $name) => CenterUser::query()->where('name', $name)->firstOrFail();

        $this->assertEquals(UserStatus::EXPIRING, $centerUserOf('임수아')->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRING, $centerUserOf('정태우')->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRED, $centerUserOf('김재현')->getUserStatus());

        // 지금 PT 이용권 진행 횟수 (박서연 18/24, 한지원 22/24, 유다인 15/24, 정태우 5/12)
        foreach (['박서연' => [24, 18], '한지원' => [24, 22], '유다인' => [24, 15], '정태우' => [12, 5]] as $name => [$lessonCount, $usedCount]) {
            $ptTicket = $centerUserOf($name)->currentPtTicket;
            $this->assertEquals([$lessonCount, $usedCount], [$ptTicket->lesson_count, $ptTicket->getUsedCount()], $name);
        }

        // 송예진은 PT 이용권이 없다 (대표 회원 표 트레이너 칸이 비어 있다)
        $this->assertEquals(0, $centerUserOf('송예진')->ptTickets()->count());
    }
}
