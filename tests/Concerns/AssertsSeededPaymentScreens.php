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

trait AssertsSeededPaymentScreens
{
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

    protected function assertRecentPaymentCount(int $expectedCount): void
    {
        $owner = Center::query()->where('code', 'KS482')->firstOrFail()->owner;

        $this->actingAs($owner)
            ->json('get', '/api/owner/payments', ['started_at' => today()->subDays(6)->toDateString(), 'ended_at' => today()->toDateString(), 'per_page' => 8])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', $expectedCount);
    }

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

    protected function assertPaymentBoardTicketsKeepUserStatuses(): void
    {
        $centerUserOf = fn (string $name) => CenterUser::query()->where('name', $name)->firstOrFail();

        $this->assertEquals(UserStatus::EXPIRING, $centerUserOf('임수아')->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRING, $centerUserOf('정태우')->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRED, $centerUserOf('김재현')->getUserStatus());

        foreach (['박서연' => [24, 18], '한지원' => [24, 22], '유다인' => [24, 15], '정태우' => [12, 5]] as $name => [$lessonCount, $usedCount]) {
            $ptTicket = $centerUserOf($name)->currentPtTicket;
            $this->assertEquals([$lessonCount, $usedCount], [$ptTicket->lesson_count, $ptTicket->getUsedCount()], $name);
        }

        $this->assertEquals(0, $centerUserOf('송예진')->ptTickets()->count());
    }
}
