<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Resources\MembershipResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

class PaymentsTest extends BaseTestCase
{
    use CreatesTrainers;

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $parkJungho;

    private CenterUser $leeJihoon;

    private CenterUser $yuDain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-20 15:00:00'));

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'contact' => '0212345678',
        ]);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '이지훈']);
        $this->yuDain = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '유다인']);
    }

    private function createPtPayment(CenterUser $centerUser, Trainer $trainer, int $lessonCount, int $price, string $paidAt, array $paymentAttributes = []): Payment
    {
        $ticket = PtTicket::factory()->for($centerUser)->create([
            'trainer_id' => $trainer->id,
            'name' => $lessonCount === 1 ? '1회 PT' : "PT {$lessonCount}회",
            'lesson_count' => $lessonCount,
            'price' => $price,
        ]);

        return Payment::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_ticket_id' => $ticket->id,
            'product_name' => $ticket->name,
            'amount' => $price,
            'paid_at' => $paidAt,
            ...$paymentAttributes,
        ]);
    }

    private function createMembershipPayment(CenterUser $centerUser, int $price, string $paidAt, array $paymentAttributes = []): Payment
    {
        $membership = Membership::factory()->for($centerUser)->create(['name' => '정기 1개월', 'months' => 1, 'price' => $price]);

        return Payment::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'membership_id' => $membership->id,
            'product_name' => $membership->name,
            'amount' => $price,
            'paid_at' => $paidAt,
            ...$paymentAttributes,
        ]);
    }

    private function refundedAttributes(int $refundAmount, string $refundedAt): array
    {
        return ['status' => PaymentStatus::REFUNDED, 'refunded_at' => $refundedAt, 'refund_amount' => $refundAmount];
    }

    private function createLesson(PtTicket $ticket, string $scheduledStartedAt, string $status, array $attributes = []): Lesson
    {
        return Lesson::factory()->for($ticket)->create([
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => Carbon::parse($scheduledStartedAt)->addHour()->format('Y-m-d H:i:s'),
            'status' => $status,
            ...$attributes,
        ]);
    }

    private function refund(Payment $payment, int $refundAmount)
    {
        return $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => $refundAmount]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터_결제_내역을_기간으로_조회할_수_있다()
    {
        $today = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');
        $endOfDay = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-20 23:59:59');
        $refunded = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 1380000, '2026-05-19 16:30:00', $this->refundedAttributes(1380000, '2026-05-19 17:00:00'));
        $membership = $this->createMembershipPayment($this->yuDain, 89000, '2026-05-14 00:00:00');
        $beforePeriod = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 720000, '2026-05-13 23:59:59');
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 120000, '2026-05-21 00:00:00');
        $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->yeoksam->id]), $this->parkJungho, 1, 50000, '2026-05-18 10:00:00');

        $response = $this->actingAs($this->owner)
            ->json('get', '/api/owner/payments', ['started_at' => '2026-05-14', 'ended_at' => '2026-05-20'])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.per_page', 10);

        $this->assertEquals([$endOfDay->id, $today->id, $refunded->id, $membership->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.1.center_user.name', '유다인')
            ->assertJsonPath('data.1.trainer.name', '박정호')
            ->assertJsonPath('data.2.status', PaymentStatus::REFUNDED)
            ->assertJsonPath('data.3.trainer', null);

        $this->json('get', '/api/owner/payments')->assertStatus(200)->assertJsonPath('meta.total', 6);
        $this->assertContains($beforePeriod->id, collect($this->json('get', '/api/owner/payments', ['started_at' => '2026-05-13', 'ended_at' => '2026-05-13'])->json('data'))->pluck('id')->all());

        $this->json('get', '/api/owner/payments', ['started_at' => '2026-05-14', 'ended_at' => '2026-05-20', 'per_page' => 2, 'page' => 2])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.0.id', $refunded->id);

        $this->json('get', '/api/owner/payments', ['started_at' => '2026-05-20', 'ended_at' => '2026-05-14'])->assertStatus(422)->assertJsonValidationErrors('ended_at');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_내역_숫자_카드를_조회할_수_있다()
    {
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 30000, '2026-05-01 00:00:00');
        $deletedTicketPayment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 20000, '2026-05-20 14:00:00');
        $deletedTicketPayment->ptTicket->delete();
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 15, 48200, '2026-05-10 10:00:00', $this->refundedAttributes(40000, '2026-05-21 00:00:00'));
        $this->createMembershipPayment($this->yuDain, 20000, '2026-05-15 10:00:00', $this->refundedAttributes(15000, '2026-05-16 10:00:00'));

        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 60000, '2026-04-01 00:00:00');
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 40000, '2026-04-20 23:59:59', $this->refundedAttributes(40000, '2026-04-25 10:00:00'));

        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 35000, '2026-04-28 10:00:00', $this->refundedAttributes(35000, '2026-05-01 00:00:00'));

        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 70000, '2026-04-30 12:00:00');
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 10000, '2026-05-21 00:00:00');
        $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->yeoksam->id]), $this->parkJungho, 1, 999000, '2026-05-05 10:00:00');
        $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, 1, 999000, '2026-04-05 10:00:00');

        $expected = [
            'started_at' => '2026-05-01',
            'ended_at' => '2026-05-20',
            'sales_amount' => 118200,
            'sales_change_rate' => 18.2,
            'single_pt_amount' => 50000,
            'single_pt_count' => 2,
            'membership_amount' => 20000,
            'membership_count' => 1,
            'refund_amount' => 35000 + 15000,
            'refund_count' => 2,
        ];

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/payments/summary', ['started_at' => '2026-05-01', 'ended_at' => '2026-05-20'])
            ->assertStatus(200)
            ->assertJsonPath('data', $expected);

        $this->json('get', '/api/owner/payments/summary')
            ->assertStatus(200)
            ->assertJsonPath('data', $expected);

        $this->json('get', '/api/owner/payments/summary', ['started_at' => '2026-05-20', 'ended_at' => '2026-05-01'])->assertStatus(422)->assertJsonValidationErrors('ended_at');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지난_기간_매출이_없으면_증감률을_null로_받는다()
    {
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-10 10:00:00');

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/payments/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.sales_amount', 90000)
            ->assertJsonPath('data.sales_change_rate', null);

        $this->json('get', '/api/owner/payments/summary', ['started_at' => '2026-03-01', 'ended_at' => '2026-03-31'])
            ->assertStatus(200)
            ->assertJsonPath('data.sales_amount', 0)
            ->assertJsonPath('data.sales_change_rate', null)
            ->assertJsonPath('data.single_pt_count', 0)
            ->assertJsonPath('data.refund_amount', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_상세를_조회할_수_있다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/payments/{$payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.center_user.name', '유다인')
            ->assertJsonPath('data.trainer.name', '박정호')
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center.business_number', '1234567890')
            ->assertJsonPath('data.center.address', '서울 강남구 테헤란로 123, 5층')
            ->assertJsonPath('data.center.contact', '0212345678')
            ->assertJsonPath('data.center.owner.name', '박지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_상세에서_거래명세서의_공급가액과_세액을_받는다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 50000, '2026-05-20 14:22:00');

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/payments/{$payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.supply_amount', 45455)
            ->assertJsonPath('data.tax_amount', 4545)
            ->assertJsonPath('data.refund_supply_amount', null)
            ->assertJsonPath('data.refund_tax_amount', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 환불한_결제의_거래명세서_세액은_환불하고_남은_금액의_세액과_맞는다()
    {
        $partial = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 50000, '2026-05-20 14:22:00', $this->refundedAttributes(20000, '2026-05-20 14:30:00'));
        $full = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 50000, '2026-05-20 14:22:00', $this->refundedAttributes(50000, '2026-05-20 14:30:00'));

        foreach ([[$partial, 18182, 1818], [$full, 45455, 4545]] as [$payment, $refundSupplyAmount, $refundTaxAmount]) {
            $this->actingAs($this->owner)
                ->json('get', "/api/owner/payments/{$payment->id}")
                ->assertStatus(200)
                ->assertJsonPath('data.supply_amount', 45455)
                ->assertJsonPath('data.tax_amount', 4545)
                ->assertJsonPath('data.refund_supply_amount', $refundSupplyAmount)
                ->assertJsonPath('data.refund_tax_amount', $refundTaxAmount);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_기록한_현장_결제는_토스_영수증이_없다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 50000, '2026-05-20 14:22:00');

        $this->actingAs($this->owner)->json('get', '/api/owner/payments')->assertStatus(200)->assertJsonPath('data.0.is_toss_payment', 0);

        $this->json('get', "/api/owner/payments/{$payment->id}/receipt")
            ->assertStatus(403)
            ->assertJsonPath('message', '회원앱에서 결제한 결제만 영수증을 출력할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_결제_상세를_조회할_수_없다()
    {
        $seolleungPayment = $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, 1, 90000, '2026-05-20 10:00:00');
        $yeoksamPayment = $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->yeoksam->id]), $this->parkJungho, 1, 90000, '2026-05-20 10:00:00');

        foreach ([$seolleungPayment, $yeoksamPayment] as $payment) {
            $this->actingAs($this->owner)
                ->json('get', "/api/owner/payments/{$payment->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 헬스장 결제만 볼 수 있습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_PT_결제를_환불할_수_있다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 12, 1380000, '2026-05-19 16:30:00');
        $ticket = $payment->ptTicket;
        $completed = $this->createLesson($ticket, '2026-05-19 19:00:00', LessonStatus::COMPLETED);
        $scheduled = $this->createLesson($ticket, '2026-05-22 19:00:00', LessonStatus::SCHEDULED);
        $nextScheduled = $this->createLesson($ticket, '2026-05-25 19:00:00', LessonStatus::SCHEDULED);
        $otherLesson = $this->createLesson(PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]), '2026-05-22 20:00:00', LessonStatus::SCHEDULED);

        $this->refund($payment, 1380000)
            ->assertStatus(200)
            ->assertJsonPath('data.status', PaymentStatus::REFUNDED)
            ->assertJsonPath('data.refunded_at', '2026-05-20 15:00:00')
            ->assertJsonPath('data.refund_amount', 1380000)
            ->assertJsonPath('data.amount', 1380000);

        $payment->refresh();
        $this->assertEquals([PaymentStatus::REFUNDED, '2026-05-20 15:00:00', 1380000, 1380000], [$payment->status, $payment->refunded_at, $payment->refund_amount, $payment->amount]);
        $this->assertEquals('2026-05-20 15:00:00', $ticket->fresh()->refunded_at);

        $this->assertEquals(LessonStatus::COMPLETED, $completed->fresh()->status);
        $this->assertEquals(LessonStatus::CANCELED, $scheduled->fresh()->status);
        $this->assertEquals(LessonStatus::CANCELED, $nextScheduled->fresh()->status);
        $this->assertEquals(LessonStatus::SCHEDULED, $otherLesson->fresh()->status);

        $this->assertFalse(PtTicket::query()->alive()->whereKey($ticket->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_PT_결제를_환불해도_진행_중인_수업은_그대로다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 12, 1380000, '2026-05-19 16:30:00');
        $ticket = $payment->ptTicket;
        $inProgress = $this->createLesson($ticket, '2026-05-20 14:30:00', LessonStatus::IN_PROGRESS, ['started_at' => '2026-05-20 14:31:00']);
        $scheduled = $this->createLesson($ticket, '2026-05-22 19:00:00', LessonStatus::SCHEDULED);

        $this->refund($payment, 1380000)->assertStatus(200);

        $this->assertEquals([LessonStatus::IN_PROGRESS, '2026-05-20 14:31:00'], [$inProgress->fresh()->status, $inProgress->fresh()->started_at]);
        $this->assertEquals(LessonStatus::CANCELED, $scheduled->fresh()->status);
        $this->assertEquals('2026-05-20 15:00:00', $ticket->fresh()->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_금액보다_적게_환불할_수_있다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 12, 1380000, '2026-05-19 16:30:00');
        $payment->ptTicket->delete();

        $this->refund($payment, 1240000)
            ->assertStatus(200)
            ->assertJsonPath('data.status', PaymentStatus::REFUNDED)
            ->assertJsonPath('data.refund_amount', 1240000)
            ->assertJsonPath('data.amount', 1380000);

        $this->assertEquals([PaymentStatus::REFUNDED, 1240000], [$payment->fresh()->status, $payment->fresh()->refund_amount]);
        $this->assertEquals('2026-05-20 15:00:00', PtTicket::withTrashed()->findOrFail($payment->pt_ticket_id)->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권_결제를_환불하면_회원권이_끝난다()
    {
        $payment = $this->createMembershipPayment($this->yuDain, 89000, '2026-05-17 10:00:00');
        $membership = $payment->membership;
        $this->assertEquals(1, $membership->isActive());

        $this->refund($payment, 89000)
            ->assertStatus(200)
            ->assertJsonPath('data.status', PaymentStatus::REFUNDED);

        $membership->refresh();
        $this->assertEquals('2026-05-20 15:00:00', $membership->refunded_at);
        $this->assertEquals(0, MembershipResource::make($membership)->resolve()['is_active']);
        $this->assertFalse(Membership::query()->alive()->whereKey($membership->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_결제를_환불할_수_없다()
    {
        $seolleungPayment = $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, 1, 90000, '2026-05-20 10:00:00');
        $yeoksamPayment = $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->yeoksam->id]), $this->parkJungho, 1, 90000, '2026-05-20 10:00:00');

        foreach ([$seolleungPayment, $yeoksamPayment] as $payment) {
            $this->refund($payment, 90000)
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 헬스장 결제만 환불할 수 있습니다.');

            $this->assertEquals(PaymentStatus::PAID, $payment->fresh()->status);
            $this->assertNull($payment->ptTicket->fresh()->refunded_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미_환불한_결제를_다시_환불할_수_없다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 12, 1380000, '2026-05-19 16:30:00');
        $this->refund($payment, 1240000)->assertStatus(200);

        $this->travel(1)->hours();

        $this->refund($payment, 1380000)
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 환불한 결제입니다.');

        $payment->refresh();
        $this->assertEquals(['2026-05-20 15:00:00', 1240000], [$payment->refunded_at, $payment->refund_amount]);
        $this->assertEquals('2026-05-20 15:00:00', $payment->ptTicket->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_금액보다_큰_금액으로_환불할_수_없다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 89000, '2026-05-17 10:00:00');
        $scheduled = $this->createLesson($payment->ptTicket, '2026-05-22 19:00:00', LessonStatus::SCHEDULED);

        $this->refund($payment, 89001)
            ->assertStatus(403)
            ->assertJsonPath('message', '환불 금액은 결제 금액보다 클 수 없습니다.');

        $this->assertEquals(PaymentStatus::PAID, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->refund_amount);
        $this->assertNull($payment->ptTicket->fresh()->refunded_at);
        $this->assertEquals(LessonStatus::SCHEDULED, $scheduled->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_환불_금액을_1원_이상_숫자로_넣어야_한다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 89000, '2026-05-17 10:00:00');

        foreach ([0, -1, 10000000000, '89,000', null] as $refundAmount) {
            $this->actingAs($this->owner)
                ->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => $refundAmount])
                ->assertStatus(422)
                ->assertJsonValidationErrors('refund_amount');
        }

        $this->assertEquals(PaymentStatus::PAID, $payment->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_API_를_쓸_수_없다()
    {
        $payment = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-20 10:00:00');

        $this->actingAs($this->kimMinsu);

        $this->json('get', '/api/owner/payments')->assertStatus(401);
        $this->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 90000])->assertStatus(401);

        $this->assertEquals(PaymentStatus::PAID, $payment->fresh()->status);
    }

    private function createAcceptedTicket(CenterUser $centerUser, Trainer $trainer, int $price = 60000): PtTicket
    {
        return PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'name' => '1회 PT권', 'lesson_count' => 1, 'price' => $price]);
    }

    private function storePayment(PtTicket $ptTicket, array $data = [])
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/payments', ['pt_ticket_id' => $ptTicket->id, 'method' => PaymentMethod::CARD, ...$data]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_예약_수락으로_생긴_이용권에_결제를_남길_수_있다()
    {
        $ptTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu);

        $this->storePayment($ptTicket, ['method' => PaymentMethod::CARD, 'installment_months' => 3, 'amount' => 1])
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.name', '이지훈')
            ->assertJsonPath('data.trainer.name', '김민수');

        $payment = Payment::query()->sole();
        $this->assertEquals(
            [$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, null, $ptTicket->id, '1회 PT권', 60000, PaymentMethod::CARD, 3, PaymentStatus::PAID, '2026-05-20 15:00:00'],
            [$payment->center_id, $payment->center_user_id, $payment->trainer_id, $payment->membership_id, $payment->pt_ticket_id, $payment->product_name, $payment->amount, $payment->method, $payment->installment_months, $payment->status, $payment->paid_at]
        );

        $this->json('get', '/api/owner/payments/summary')->assertStatus(200)->assertJsonPath('data.single_pt_count', 1)->assertJsonPath('data.single_pt_amount', 60000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제가_있는_이용권에_결제를_다시_남길_수_없다()
    {
        $ptTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu);

        $this->storePayment($ptTicket)->assertStatus(200);

        $this->storePayment($ptTicket)
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 결제를 남긴 이용권입니다.');

        Payment::query()->update(['status' => PaymentStatus::REFUNDED, 'refunded_at' => now()->format('Y-m-d H:i:s'), 'refund_amount' => 60000]);
        $this->storePayment($ptTicket)->assertStatus(403)->assertJsonPath('message', '이미 결제를 남긴 이용권입니다.');

        $this->assertEquals(1, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_0원_이용권에_결제를_남기지_않는다()
    {
        $ptTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu, 0);

        $this->storePayment($ptTicket)
            ->assertStatus(403)
            ->assertJsonPath('message', '0원 이용권은 결제를 남기지 않습니다.');

        $this->assertEquals(0, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_이용권에_결제를_남길_수_없다()
    {
        $seolleungTicket = $this->createAcceptedTicket(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu);
        $yeoksamTicket = $this->createAcceptedTicket(CenterUser::factory()->create(['center_id' => $this->yeoksam->id]), $this->kimMinsu);
        $deletedTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu);
        $deletedTicket->delete();

        foreach ([$seolleungTicket->id, $yeoksamTicket->id, $deletedTicket->id, $deletedTicket->id + 100] as $ptTicketId) {
            $this->actingAs($this->owner)
                ->json('post', '/api/owner/payments', ['pt_ticket_id' => $ptTicketId, 'method' => PaymentMethod::CASH])
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 헬스장 이용권에만 결제를 남길 수 있습니다.');
        }

        $this->assertEquals(0, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_카드가_아닌_결제_기록에_할부를_고를_수_없다()
    {
        $ptTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu);

        $this->storePayment($ptTicket, ['method' => PaymentMethod::TRANSFER, 'installment_months' => 3])
            ->assertStatus(403)
            ->assertJsonPath('message', '할부는 카드 결제만 고를 수 있습니다.');

        $this->storePayment($ptTicket, ['method' => null])->assertStatus(422)->assertJsonValidationErrors('method');
        $this->storePayment($ptTicket, ['installment_months' => 1])->assertStatus(422)->assertJsonValidationErrors('installment_months');

        $this->assertEquals(0, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제를_남길_때_트레이너_명부_행_이용권_순서로_잡는다()
    {
        $ptTicket = $this->createAcceptedTicket($this->leeJihoon, $this->kimMinsu);
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->leeJihoon, $ptTicket], [Payment::class]);

        $this->storePayment($ptTicket)->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'PtTicket', 'new Payment'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이번달_정산_현황을_조회할_수_있다()
    {
        $singleTicket = PtTicket::factory()->for($this->leeJihoon)->refunded()->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 1, 'price' => 90000]);
        $thirtyTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 30, 'price' => 2700000]);
        $fifteenTicket = PtTicket::factory()->for($this->yuDain)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 15, 'price' => 800000]);
        $fifteenTicket->delete();

        $this->createLesson($singleTicket, '2026-05-01 00:00:00', LessonStatus::COMPLETED);
        $this->createLesson($thirtyTicket, '2026-05-10 19:00:00', LessonStatus::COMPLETED);
        $this->createLesson($fifteenTicket, '2026-05-31 23:00:00', LessonStatus::COMPLETED);
        $this->createLesson($thirtyTicket, '2026-05-25 19:00:00', LessonStatus::SCHEDULED);
        $this->createLesson($thirtyTicket, '2026-05-11 19:00:00', LessonStatus::CANCELED);
        $this->createLesson($thirtyTicket, '2026-04-30 23:00:00', LessonStatus::COMPLETED);
        $this->createLesson($thirtyTicket, '2026-06-01 00:00:00', LessonStatus::COMPLETED);
        $this->createLesson(PtTicket::factory()->for($this->yuDain)->create(['trainer_id' => $this->parkJungho->id, 'lesson_count' => 1, 'price' => 90000]), '2026-05-10 10:00:00', LessonStatus::COMPLETED);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id]);
        $this->createLesson(PtTicket::factory()->for($seolleungCenterUser)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 1, 'price' => 90000]), '2026-05-10 10:00:00', LessonStatus::COMPLETED);

        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-12 10:00:00');
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-31 23:59:59', $this->refundedAttributes(90000, '2026-05-31 23:59:59'));
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-04-30 23:59:59');
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 90000, '2026-05-12 10:00:00');
        $this->createPtPayment($seolleungCenterUser, $this->kimMinsu, 1, 90000, '2026-05-12 10:00:00');

        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/settlement')
            ->assertStatus(200)
            ->assertJsonPath('data', [
                'lesson_count' => 3,
                'payment_count' => 2,
                'settlement_amount' => 90000 + 90000 + 53333,
            ]);

        $noCenterTrainer = Trainer::factory()->create(['center_id' => null]);
        $resignedTrainer = $this->createTrainer('퇴사 트레이너', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        $this->createPtPayment($this->yuDain, $resignedTrainer, 1, 90000, '2026-05-12 10:00:00');

        foreach ([$noCenterTrainer, $resignedTrainer] as $trainer) {
            $this->actingAs($trainer)
                ->json('get', '/api/trainer/settlement')
                ->assertStatus(200)
                ->assertJsonPath('data', ['lesson_count' => 0, 'payment_count' => 0, 'settlement_amount' => 0]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_정산액은_차감한_수업에_지급률을_곱해_월_합계에서_한_번_반올림한다()
    {
        // 회당 100000 / 3 원. 버림으로 더하면 99999, 월 합계 반올림은 100000 이다
        $ticket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 3, 'price' => 100000]);
        $this->createLesson($ticket, '2026-05-02 10:00:00', LessonStatus::COMPLETED);
        $this->createLesson($ticket, '2026-05-03 10:00:00', LessonStatus::CANCELED)->update(['is_late_canceled' => 1]);
        $this->createLesson($ticket, '2026-05-04 10:00:00', LessonStatus::CANCELED)->update(['is_late_canceled' => 1, 'is_no_show' => 1]);
        // 0원: 차감하지 않은 취소, 복구, 확인 대기, 이의, 대표 보류
        $this->createLesson($ticket, '2026-05-05 10:00:00', LessonStatus::CANCELED);
        $this->createLesson($ticket, '2026-05-06 10:00:00', LessonStatus::CANCELED)->update(['restored_at' => '2026-05-07 10:00:00']);
        foreach (['2026-05-08' => 'PENDING', '2026-05-09' => 'DISPUTED'] as $date => $status) {
            Lesson::query()->whereKey($this->createLesson($ticket, "{$date} 10:00:00", LessonStatus::COMPLETED)->id)->update(['member_confirm_status' => $status]);
        }
        $held = $this->createLesson($ticket, '2026-05-10 10:00:00', LessonStatus::COMPLETED);
        DB::table('settlement_holds')->insert(['lesson_id' => $held->id, 'reason' => '확인 필요', 'owner_id' => $this->owner->id]);
        // 트레이너가 이의를 낸 수업(대표 없이 trainer_id 만 있다)도 같이 빠진다
        $objected = $this->createLesson($ticket, '2026-05-11 10:00:00', LessonStatus::COMPLETED);
        DB::table('settlement_holds')->insert(['lesson_id' => $objected->id, 'reason' => '지급률 확인', 'trainer_id' => $this->kimMinsu->id]);

        $amount = fn () => $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/settlement')->assertStatus(200)->json('data.settlement_amount');

        $this->assertSame(100000, $amount());

        DB::table('trainer_pay_settings')->insert(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id, 'pay_rate' => 50]);

        $this->assertSame(50000, $amount());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_정산액은_분수로_더해_반올림하고_이미_확정한_수업은_뺀다()
    {
        // 회당 단가 셋의 합이 300001.4999999995 원이다. 소수로 더하면 300002 가 된다
        $lessons = [];
        foreach ([[997, 99700362], [991, 99100671], [983, 98300452]] as $index => [$lessonCount, $price]) {
            $ticket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => $lessonCount, 'price' => $price]);
            $lessons[] = $this->createLesson($ticket, '2026-05-0' . ($index + 2) . ' 10:00:00', LessonStatus::COMPLETED);
        }

        $amount = fn () => $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/settlement')->assertStatus(200)->json('data.settlement_amount');

        $this->assertSame(300001, $amount());

        // 지난달에 확정한 수업의 날짜를 이번달로 옮긴 경우
        DB::table('settlement_items')->insert([
            'lesson_id' => $lessons[0]->id, 'center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id, 'month' => '2026-04',
            'price' => 99700362, 'lesson_count' => 997, 'pay_rate' => 100, 'owner_id' => $this->owner->id, 'closed_at' => '2026-05-01 10:00:00',
        ]);

        $this->assertSame(200001, $amount());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이번달_자기_결제_내역을_조회할_수_있다()
    {
        $first = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-07 10:00:00');
        $latest = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-12 10:00:00');
        $refunded = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-09 10:00:00', $this->refundedAttributes(90000, '2026-05-10 10:00:00'));
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-04-30 23:59:59');
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 90000, '2026-05-12 10:00:00');
        $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, 1, 90000, '2026-05-12 10:00:00');

        $response = $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/payments')
            ->assertStatus(200)
            ->assertJsonMissingPath('meta')
            ->assertJsonPath('data.1.status', PaymentStatus::REFUNDED);

        $this->assertEquals([$latest->id, $refunded->id, $first->id], collect($response->json('data'))->pluck('id')->all());

        $response->assertJsonPath('data.0.center_user', ['id' => $this->leeJihoon->id, 'name' => '이지훈'])
            ->assertJsonPath('data.0.paid_at', '2026-05-12 10:00:00')
            ->assertJsonPath('data.0.amount', 90000)
            ->assertJsonPath('data.0.lesson_minutes', 60);

        $this->actingAs(Trainer::factory()->create(['center_id' => null]))
            ->json('get', '/api/trainer/payments')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_결제_목록을_조건으로_조회할_수_있다()
    {
        $card = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00', ['toss_order_id' => 'PT-20260520-0001']);
        $refunded = $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 1380000, '2026-05-19 16:30:00', $this->refundedAttributes(1380000, '2026-05-19 17:00:00'));
        $cash = $this->createMembershipPayment($this->yuDain, 89000, '2026-05-10 10:00:00', ['method' => PaymentMethod::CASH]);
        $seolleung = $this->createPtPayment(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, 1, 90000, '2026-04-30 10:00:00', ['method' => PaymentMethod::TRANSFER]);

        $this->actingAs($this->admin, 'admin');

        $response = $this->json('get', '/api/admin/payments')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.toss_order_id', 'PT-20260520-0001')
            ->assertJsonMissingPath('data.0.center_user')
            ->assertJsonMissingPath('data.0.center_user_id')
            ->assertJsonMissingPath('data.0.trainer')
            ->assertJsonMissingPath('data.0.trainer_id');
        $this->assertEquals([$card->id, $refunded->id, $cash->id, $seolleung->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals($this->seolleung->id, $response->json('data.3.center.id'));

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/payments', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$seolleung->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$refunded->id], $idsOf(['status' => PaymentStatus::REFUNDED]));
        $this->assertEquals([$cash->id], $idsOf(['method' => PaymentMethod::CASH]));
        $this->assertEquals([$refunded->id, $cash->id], $idsOf(['started_at' => '2026-05-10', 'ended_at' => '2026-05-19']));
        $this->assertEquals([$cash->id, $seolleung->id], $idsOf(['order_by' => 'amount', 'order_direction' => 'asc', 'per_page' => 2]));

        $this->json('get', '/api/admin/payments', ['order_by' => 'status'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/payments', ['status' => 'CANCELED', 'method' => 'POINT'])->assertStatus(422)->assertJsonValidationErrors(['status', 'method']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_결제_상세를_조회할_수_있다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00', ['toss_order_id' => 'PT-20260520-0001']);

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/payments/{$payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.toss_order_id', 'PT-20260520-0001')
            ->assertJsonPath('data.center.id', $payment->center_id)
            ->assertJsonMissingPath('data.center_user')
            ->assertJsonMissingPath('data.trainer');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_결제를_바꿀_수_없다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/payments/{$payment->id}", 'amount' => 1, 'status' => PaymentStatus::REFUNDED])
            ->assertStatus(403)
            ->assertJsonPath('message', '결제 기록은 수정할 수 없습니다.');

        $payment->refresh();
        $this->assertEquals([2640000, PaymentStatus::PAID, null], [$payment->amount, $payment->status, $payment->refunded_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_결제_값을_조회할_수_있다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 1380000, '2026-05-20 11:08:00', ['installment_months' => 3]);
        $refunded = $this->createMembershipPayment($this->yuDain, 89000, '2026-05-19 10:00:00', $this->refundedAttributes(80000, '2026-05-19 12:00:00') + ['method' => PaymentMethod::TRANSFER]);

        $response = $this->actingAs($this->owner)->json('get', '/api/owner/payments')->assertStatus(200);

        $fields = ['id', 'center_user_id', 'trainer_id', 'membership_id', 'pt_ticket_id', 'product_name', 'amount', 'method', 'installment_months', 'status', 'paid_at', 'refunded_at', 'refund_amount'];

        $this->assertEquals([
            'id' => $payment->id,
            'center_user_id' => $this->yuDain->id,
            'trainer_id' => $this->parkJungho->id,
            'membership_id' => null,
            'pt_ticket_id' => $payment->pt_ticket_id,
            'product_name' => '1회 PT',
            'amount' => 1380000,
            'method' => PaymentMethod::CARD,
            'installment_months' => 3,
            'status' => PaymentStatus::PAID,
            'paid_at' => '2026-05-20 11:08:00',
            'refunded_at' => null,
            'refund_amount' => null,
        ], collect($response->json('data.0'))->only($fields)->all());

        $this->assertEquals([
            'id' => $refunded->id,
            'center_user_id' => $this->yuDain->id,
            'trainer_id' => null,
            'membership_id' => $refunded->membership_id,
            'pt_ticket_id' => null,
            'product_name' => '정기 1개월',
            'amount' => 89000,
            'method' => PaymentMethod::TRANSFER,
            'installment_months' => 0,
            'status' => PaymentStatus::REFUNDED,
            'paid_at' => '2026-05-19 10:00:00',
            'refunded_at' => '2026-05-19 12:00:00',
            'refund_amount' => 80000,
        ], collect($response->json('data.1'))->only($fields)->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_결제한_회원을_조회할_수_있다()
    {
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');
        $this->createPtPayment($this->leeJihoon, $this->kimMinsu, 1, 90000, '2026-05-19 10:00:00');
        $this->leeJihoon->delete();

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/payments')
            ->assertStatus(200)
            ->assertJsonPath('data.0.center_user.id', $this->yuDain->id)
            ->assertJsonPath('data.0.center_user.name', '유다인')
            ->assertJsonPath('data.1.center_user.id', $this->leeJihoon->id)
            ->assertJsonPath('data.1.center_user.name', '이지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_결제_트레이너를_조회할_수_있다()
    {
        $withdrawnTrainer = $this->createTrainer('탈퇴 트레이너', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');
        $this->createPtPayment($this->leeJihoon, $withdrawnTrainer, 1, 90000, '2026-05-19 10:00:00');
        $this->createMembershipPayment($this->yuDain, 89000, '2026-05-18 10:00:00');
        $withdrawnTrainer->delete();

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/payments')
            ->assertStatus(200)
            ->assertJsonPath('data.0.trainer.id', $this->parkJungho->id)
            ->assertJsonPath('data.0.trainer.name', '박정호')
            ->assertJsonPath('data.1.trainer.id', $withdrawnTrainer->id)
            ->assertJsonPath('data.1.trainer.name', '탈퇴 트레이너')
            ->assertJsonPath('data.2.trainer', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_결제_센터를_조회할_수_있다()
    {
        $payment = $this->createPtPayment($this->yuDain, $this->parkJungho, 1, 2640000, '2026-05-20 14:22:00');

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/payments/{$payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center.business_number', '1234567890')
            ->assertJsonPath('data.center.address', '서울 강남구 테헤란로 123, 5층')
            ->assertJsonPath('data.center.contact', '0212345678')
            ->assertJsonPath('data.center.owner.name', '박지훈');

        $this->json('get', '/api/owner/payments')
            ->assertStatus(200)
            ->assertJsonMissingPath('data.0.center');
    }
}
