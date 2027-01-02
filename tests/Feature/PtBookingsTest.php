<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\UserStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\PtProductType;
use App\Enums\PtPurpose;
use App\Enums\TrainerUserSource;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 07 PT 예약의 신청: 회원 예약 옵션, 예약 신청, 신청내역, 대기 신청 취소, 트레이너 신청 목록과 수락, 반려, 관리자 예약 신청 API.
 * 2026년 5월 13일(수) 10시를 지금으로 둔다. 김민수 강남점 가능시간은 수 ~ 금 08:00 ~ 12:00 이다
 */
class PtBookingsTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $leeJiwon;

    private CenterUser $leeJihoon;

    private PtProduct $singlePt;

    private PtProduct $trial;

    private PtProduct $thirtyPt;

    // 이지훈의 김민수 다회권. 완료 12회라 잔여 18회다
    private PtTicket $summerTicket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);
        // 결제 상품은 신청 때 결제한다 (storeBooking). 로컬과 개발서버는 센터 키 없이 .env 의 토스 테스트 키로 결제하므로 로컬 주소로 고정한다.
        // 고정하지 않으면 .env 의 APP_CLIENT_URL 이 운영 주소일 때 키 없는 센터가 결제 없이 신청해 결제 경로를 지나지 않는다 (운영서버는 PtBookingPaymentsTest)
        config(['app.client_url' => 'http://localhost:3000']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        // 회원 이지훈(로그인한 user)은 강남점을 다닌다
        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        foreach ([Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
            $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, $day, '08:00', '12:00');
        }

        $this->singlePt = $this->createProduct(['name' => '1회 PT권', 'subtitle' => '신규회원 한정!', 'lesson_count' => 1, 'price' => 60000, 'valid_months' => 12]);
        $this->trial = $this->createProduct(['type' => PtProductType::TRIAL, 'name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0, 'valid_months' => 1]);
        $this->thirtyPt = $this->createProduct(['name' => 'PT 30회', 'lesson_count' => 30, 'price' => 2000000, 'valid_months' => 12]);

        $this->summerTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '여름맞이 특가 PT 30회권', 'lesson_count' => 30, 'started_on' => '2026-02-13', 'expired_on' => '2026-06-13']);
        Lesson::factory()->count(12)->for($this->summerTicket)->completed()->create();
    }

    public function test_accepting_a_day_product_after_its_period_makes_no_ticket(): void
    {
        $this->singlePt->update(['valid_days' => 1, 'valid_months' => 0]);
        $ptBooking = $this->createBooking();
        $count = PtTicket::query()->count();

        $this->accept($ptBooking)->assertForbidden()->assertJsonPath('message', '이용 기간이 지난 뒤의 수업이라 수락할 수 없습니다.');
        $this->assertSame($count, PtTicket::query()->count());
    }

    // 김민수 강남점 상품 (1회 60분)
    private function createProduct(array $attributes = []): PtProduct
    {
        return PtProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'lesson_minutes' => 60,
            ...$attributes,
        ]);
    }

    private function createTicket(CenterUser $centerUser, Trainer $trainer, array $attributes = []): PtTicket
    {
        return PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, ...$attributes]);
    }

    // 강남점 다른 회원 (앱과 이어진 명부 행)
    private function createGangnamCenterUser(string $name): CenterUser
    {
        return CenterUser::factory()->create([
            'center_id' => $this->gangnam->id,
            'user_id' => User::factory()->create(['name' => $name, 'center_id' => $this->gangnam->id])->id,
        ]);
    }

    // 김민수 강남점 신청. 기본은 이지훈의 1회 PT권 대기 신청, 내일(목) 08:00 이다
    private function createBooking(array $attributes = [], string $scheduledStartedAt = '2026-05-14 08:00:00'): PtBooking
    {
        return PtBooking::factory()->startingAt(Carbon::parse($scheduledStartedAt))->create([
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'product_name' => '1회 PT권',
            ...$attributes,
        ]);
    }

    // 승인한 다회권 신청과 그 신청으로 생긴 수업 (수락 API 가 만드는 모양)
    private function createAcceptedBooking(array $attributes = [], string $scheduledStartedAt = '2026-05-14 08:00:00'): PtBooking
    {
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'status' => PtBookingStatus::ACCEPTED, ...$attributes], $scheduledStartedAt);
        $this->createLesson($this->summerTicket, $scheduledStartedAt)->update(['pt_booking_id' => $ptBooking->id, 'round' => $this->summerTicket->getUsedCount()]);

        return $ptBooking;
    }

    // 그 이용권의 수업
    private function createLesson(PtTicket $ptTicket, string $scheduledStartedAt, string $status = LessonStatus::SCHEDULED): Lesson
    {
        return Lesson::factory()->for($ptTicket)->create([
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => Carbon::parse($scheduledStartedAt)->addHour()->format('Y-m-d H:i:s'),
            'status' => $status,
        ]);
    }

    /*
     * 회원 예약 신청. 결제 상품(1회 PT권 등)은 결제 주문과 결제 승인(토스 승인은 가짜 응답)으로 신청하고, 무료 체험과 다회권은 예약 신청 API 로 신청한다.
     * 결제 주문이 거절되면 그 응답을, 아니면 결제 승인 응답(예약 신청과 같은 신청 한 건)을 돌려준다
     */
    private function storeBooking(array $data = [])
    {
        $params = [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
            ...$data,
        ];
        $ptProduct = isset($params['pt_product_id']) ? PtProduct::query()->find($params['pt_product_id']) : null;

        if (!$ptProduct || !$ptProduct->requiresAppPayment()) {
            return $this->actingAs($this->user)->json('post', '/api/pt-bookings', $params);
        }

        $orderResponse = $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders', $params);

        if ($orderResponse->status() !== 200) {
            return $orderResponse;
        }

        return $this->confirmOrder($orderResponse);
    }

    private function confirmOrder(TestResponse $orderResponse)
    {
        Http::fake(['api.tosspayments.com/v1/payments/confirm' => fn (HttpRequest $request) => Http::response([
            'paymentKey' => $request['paymentKey'],
            'orderId' => $request['orderId'],
            'totalAmount' => $request['amount'],
            'status' => 'DONE',
            'method' => '카드',
            'approvedAt' => '2026-05-13T10:00:00+09:00',
            'card' => ['installmentPlanMonths' => 0],
        ])]);

        return $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders/confirm', [
            'payment_key' => 'tgen_' . $orderResponse->json('data.order_id'),
            'order_id' => $orderResponse->json('data.order_id'),
            'amount' => $orderResponse->json('data.amount'),
        ]);
    }

    private function getOptions(?Trainer $trainer = null)
    {
        return $this->actingAs($this->user)->json('get', '/api/trainers/' . ($trainer ?? $this->kimMinsu)->id . '/booking-options');
    }

    // 내일(목) 이지훈이 1회 PT권으로 고를 수 있는 시작 시각
    private function getThursdaySlots(): array
    {
        return $this->actingAs($this->user)
            ->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities/slots", ['pt_product_id' => $this->singlePt->id])
            ->assertStatus(200)
            ->json('data.1.slots');
    }

    private function getTrainerBookings(int $isResponded)
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/pt-bookings', ['is_responded' => $isResponded]);
    }

    private function accept(PtBooking $ptBooking, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept");
    }

    private function reject(PtBooking $ptBooking, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_옵션을_조회할_수_있다()
    {
        // 나오지 않는 상품: 숨긴 상품, 지운 상품, 다른 트레이너 상품, 다른 센터의 김민수 상품
        $this->createProduct(['name' => 'PT 10회', 'is_visible' => 0]);
        $this->createProduct(['name' => 'PT 20회'])->delete();
        $this->createProduct(['name' => '이지원 PT', 'trainer_id' => $this->leeJiwon->id]);
        $this->createProduct(['name' => '선릉점 PT', 'center_id' => $this->seolleung->id]);
        // 만료일이 늦은 이용권은 뒤에 온다
        $laterTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '1회 PT권', 'lesson_count' => 1, 'expired_on' => '2027-05-13']);

        $data = $this->getOptions()->assertStatus(200)->json('data');

        $this->assertEquals([$this->trial->id], collect($data['trial_products'])->pluck('id')->all());
        $this->assertEquals([$this->singlePt->id, $this->thirtyPt->id], collect($data['products'])->pluck('id')->all());
        $this->assertEquals(['PT 무료 체험', 0, 60], [$data['trial_products'][0]['name'], $data['trial_products'][0]['price'], $data['trial_products'][0]['lesson_minutes']]);

        // "기존 PT 잔여 18회 사용", "2026.06.13 만료"
        $this->assertEquals([$this->summerTicket->id, $laterTicket->id], collect($data['pt_tickets'])->pluck('id')->all());
        $this->assertEquals([18, '2026-06-13'], [$data['pt_tickets'][0]['remaining_count'], $data['pt_tickets'][0]['expired_on']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_무료_체험을_받았거나_신청_중이면_예약_옵션에서_무료_체험이_빠진다()
    {
        // 반려된 무료 체험 신청만 있으면 그대로 나온다
        $this->createBooking(['pt_product_id' => $this->trial->id, 'status' => PtBookingStatus::REJECTED]);
        $this->assertCount(1, $this->getOptions()->assertStatus(200)->json('data.trial_products'));

        // 다른 트레이너의 무료 체험을 신청 중이다
        $leeJiwonTrial = PtProduct::factory()->trial()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->leeJiwon->id]);
        $pendingTrial = $this->createBooking(['trainer_id' => $this->leeJiwon->id, 'pt_product_id' => $leeJiwonTrial->id]);
        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));

        // 무료 체험 이용권을 받았다 (지운 이용권도 센다)
        $pendingTrial->update(['status' => PtBookingStatus::CANCELED]);
        $this->createTicket($this->leeJihoon, $this->leeJiwon, ['type' => PtProductType::TRIAL, 'name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0])->delete();
        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_쓸_수_없는_이용권은_예약_옵션에서_볼_수_없다()
    {
        // 잔여 1회에 대기 신청 1건, 만료, 환불, 다른 트레이너 이용권, 남의 이용권
        $fullyBooked = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '1회 PT권', 'lesson_count' => 1]);
        $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $fullyBooked->id]);
        $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '지난 PT'])->update(['started_on' => '2025-11-01', 'expired_on' => '2026-05-12']);
        $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '환불 PT', 'refunded_at' => '2026-05-10 10:00:00']);
        $this->createTicket($this->leeJihoon, $this->leeJiwon, ['name' => '이지원 PT']);
        $this->createTicket($this->createGangnamCenterUser('박지영'), $this->kimMinsu, ['name' => '박지영 PT']);

        $this->assertEquals([$this->summerTicket->id], collect($this->getOptions()->assertStatus(200)->json('data.pt_tickets'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터_트레이너가_아니면_예약_옵션을_조회할_수_없다()
    {
        $otherCenterTrainer = $this->createTrainer('박정호', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $onLeaveTrainer = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);

        foreach ([$otherCenterTrainer, $onLeaveTrainer] as $trainer) {
            $this->getOptions($trainer)->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        }

        // 경로의 id 는 트레이너 표의 id 라 없는 트레이너는 찾지 못한다 (회원 계정 id 를 넣어도 트레이너로 읽히지 않는다)
        $this->actingAs($this->user)->json('get', '/api/trainers/' . (Trainer::withTrashed()->max('id') + 1) . '/booking-options')->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_고르지_않았으면_예약_옵션을_조회할_수_없다()
    {
        $this->user->update(['center_id' => $this->seolleung->id]);

        $this->getOptions()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_PT_상품으로_예약을_신청할_수_있다()
    {
        $this->fakeFcm();

        $response = $this->storeBooking([
            'start_time' => '09:00',
            'purposes' => [PtPurpose::DIET, PtPurpose::EXERCISE_LEARNING],
            'description' => '오늘 무릎이 조금 아파요. 하체 강도 조절 부탁드립니다.',
        ])->assertStatus(200);

        $response->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center_user_id', $this->leeJihoon->id)
            ->assertJsonPath('data.trainer_id', $this->kimMinsu->id)
            ->assertJsonPath('data.pt_product_id', $this->singlePt->id)
            ->assertJsonPath('data.pt_ticket_id', null)
            ->assertJsonPath('data.product_name', '1회 PT권')
            ->assertJsonPath('data.lesson_minutes', 60)
            ->assertJsonPath('data.scheduled_started_at', '2026-05-14 09:00:00')
            ->assertJsonPath('data.scheduled_ended_at', '2026-05-14 10:00:00')
            ->assertJsonPath('data.purposes', [PtPurpose::DIET, PtPurpose::EXERCISE_LEARNING])
            ->assertJsonPath('data.description', '오늘 무릎이 조금 아파요. 하체 강도 조절 부탁드립니다.')
            ->assertJsonPath('data.status', PtBookingStatus::PENDING);
        $this->assertDatabaseHas('pt_bookings', ['id' => $response->json('data.id'), 'status' => PtBookingStatus::PENDING, 'pt_ticket_id' => null]);

        // 그 시각이 빈 시간에서 빠진다
        $this->assertEquals(['08:00', '10:00', '11:00'], $this->getThursdaySlots());

        // 트레이너에게 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_REQUESTED)->sole();
        $this->assertEquals(
            [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id, '이지훈', 'PT 예약을 신청했어요', $response->json('data.id')],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다회권으로_예약을_신청할_수_있다()
    {
        $this->summerTicket->update(['lesson_minutes' => 50]);

        $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id])
            ->assertStatus(200)
            ->assertJsonPath('data.pt_product_id', null)
            ->assertJsonPath('data.pt_ticket_id', $this->summerTicket->id)
            ->assertJsonPath('data.product_name', '여름맞이 특가 PT 30회권')
            ->assertJsonPath('data.lesson_minutes', 50)
            ->assertJsonPath('data.scheduled_ended_at', '2026-05-14 08:50:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_요청에_보낸_센터와_상관없이_지금_센터로_신청된다()
    {
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id]);

        $response = $this->storeBooking([
            'center_id' => $this->seolleung->id,
            'center_user_id' => $seolleungCenterUser->id,
            'status' => PtBookingStatus::ACCEPTED,
            'product_name' => 'PT 무료 체험',
        ])->assertStatus(200);

        $this->assertDatabaseHas('pt_bookings', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'status' => PtBookingStatus::PENDING,
            'product_name' => '1회 PT권',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_빈_시간이_아니면_예약을_신청할_수_없다()
    {
        // 다른 회원 대기 신청(목 09:00), 수업(목 10:00)
        $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id], '2026-05-14 09:00:00');
        $this->createLesson($this->createTicket($this->createGangnamCenterUser('김민지'), $this->kimMinsu), '2026-05-14 10:00:00');

        $cases = [
            '가능시간 밖' => ['date' => '2026-05-14', 'start_time' => '13:00'],
            '예약 단위 칸이 아닌 시각' => ['date' => '2026-05-14', 'start_time' => '08:30'],
            '지난 시각' => ['date' => '2026-05-13', 'start_time' => '09:00'],
            '어제' => ['date' => '2026-05-12', 'start_time' => '09:00'],
            '14일 뒤' => ['date' => '2026-05-27', 'start_time' => '08:00'],
            '다른 회원 대기 신청' => ['date' => '2026-05-14', 'start_time' => '09:00'],
            '수업' => ['date' => '2026-05-14', 'start_time' => '10:00'],
        ];

        foreach ($cases as $label => $data) {
            $this->storeBooking($data)->assertStatus(403)->assertJsonPath('message', '예약할 수 없는 시간입니다. 다른 시간을 골라 주세요.');
        }

        $this->assertEquals(0, PtBooking::query()->where('center_user_id', $this->leeJihoon->id)->count());

        // 7일 안의 마지막 날(다음 주 화요일)은 된다
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::TUE, '08:00', '12:00');
        $this->storeBooking(['date' => '2026-05-26', 'start_time' => '08:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30분_안에_시작하는_시각으로_예약을_신청할_수_없다()
    {
        // 지금은 수 10:00 이다. 시작 시각이 지금과 같으면 지난 시각이라 신청하지 않는다 (시간 칸도 내주지 않는다, HasScheduledTime::isStartPassed)
        $this->storeBooking(['date' => '2026-05-13', 'start_time' => '10:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '예약할 수 없는 시간입니다. 다른 시간을 골라 주세요.');
        $this->assertEquals(0, PtBooking::query()->count());

        $this->travelTo(Carbon::parse('2026-05-13 09:29:59'));
        $this->storeBooking(['date' => '2026-05-13', 'start_time' => '10:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_시간에_신청한_예약이_있으면_새로_신청할_수_없다()
    {
        // 다른 트레이너(이지원)에게 같은 시간 대기 신청, 같은 시간 수업이 있다
        $this->createBooking(['trainer_id' => $this->leeJiwon->id, 'pt_product_id' => null], '2026-05-14 08:30:00');
        $this->createLesson($this->createTicket($this->leeJihoon, $this->leeJiwon), '2026-05-15 08:00:00');

        foreach ([['date' => '2026-05-14', 'start_time' => '08:00'], ['date' => '2026-05-15', 'start_time' => '08:00']] as $data) {
            $this->storeBooking($data)->assertStatus(403)->assertJsonPath('message', '같은 시간에 신청한 예약이 있습니다.');
        }

        // 취소된 수업 시간은 된다
        Lesson::query()->where('scheduled_started_at', '2026-05-15 08:00:00')->update(['status' => LessonStatus::CANCELED]);
        $this->storeBooking(['date' => '2026-05-15', 'start_time' => '08:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_고를_수_없는_상품으로_예약할_수_없다()
    {
        $products = [
            '다른 트레이너 상품' => $this->createProduct(['trainer_id' => $this->leeJiwon->id]),
            '숨긴 상품' => $this->createProduct(['is_visible' => 0]),
            '지운 상품' => tap($this->createProduct())->delete(),
        ];

        foreach ($products as $label => $product) {
            $this->storeBooking(['pt_product_id' => $product->id])->assertStatus(403)->assertJsonPath('message', '예약할 수 없는 상품입니다.');
        }

        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_쓸_수_없는_이용권으로_예약할_수_없다()
    {
        $ptTickets = [
            '남의 이용권' => $this->createTicket($this->createGangnamCenterUser('박지영'), $this->kimMinsu),
            '다른 트레이너 이용권' => $this->createTicket($this->leeJihoon, $this->leeJiwon),
            '환불한 이용권' => $this->createTicket($this->leeJihoon, $this->kimMinsu, ['refunded_at' => '2026-05-12 15:00:00']),
        ];

        foreach ($ptTickets as $label => $ptTicket) {
            $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id])->assertStatus(403)->assertJsonPath('message', '예약할 수 없는 상품입니다.');
        }

        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남은_횟수가_없는_이용권으로_예약할_수_없다()
    {
        // 잔여 1회에 대기 신청 1건이 있다
        $ptTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '1회 PT권', 'lesson_count' => 1]);
        $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id], '2026-05-15 08:00:00');

        $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '남은 횟수가 없습니다.');

        // 대기 신청이 취소되면 다시 신청할 수 있다
        PtBooking::query()->update(['status' => PtBookingStatus::CANCELED]);
        $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용권_기간_밖의_날짜로_예약할_수_없다()
    {
        // 내일 만료되는 이용권으로 모레, 모레 시작하는 이용권으로 내일 신청한다
        $expiring = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['started_on' => '2026-04-14', 'expired_on' => '2026-05-14']);
        $notStarted = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['started_on' => '2026-05-15', 'expired_on' => '2026-11-15']);

        foreach ([[$expiring, '2026-05-15'], [$notStarted, '2026-05-14']] as [$ptTicket, $date]) {
            $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id, 'date' => $date])
                ->assertStatus(403)
                ->assertJsonPath('message', '이용권 기간 밖의 날짜입니다.');
        }

        // 만료일 당일은 된다
        $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $expiring->id, 'date' => '2026-05-14'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_무료_체험을_두_번_신청할_수_없다()
    {
        // 무료 체험 신청 중
        $this->storeBooking(['pt_product_id' => $this->trial->id])->assertStatus(200);
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'start_time' => '10:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');

        // 무료 체험 이용권(지운 것 포함)을 받았다
        PtBooking::query()->update(['status' => PtBookingStatus::CANCELED]);
        $this->createTicket($this->leeJihoon, $this->leeJiwon, ['type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0])->delete();
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'start_time' => '10:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터_트레이너가_아니면_예약을_신청할_수_없다()
    {
        $otherCenterTrainer = $this->createTrainer('박정호', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $onLeaveTrainer = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $withdrawnTrainer = $this->createTrainer('최서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawnTrainer->delete();

        // 없는 트레이너 id 도 같은 문구다 (trainer_id 는 트레이너 표의 id 다)
        foreach ([$otherCenterTrainer->id, $onLeaveTrainer->id, $withdrawnTrainer->id, Trainer::withTrashed()->max('id') + 1, 0] as $trainerId) {
            $this->storeBooking(['trainer_id' => $trainerId])->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_신청이_잠금을_기다리는_사이_트레이너가_예약할_수_없게_되면_신청되지_않는다()
    {
        // 잠금 전 확인을 통과한 뒤 트레이너가 근무 센터를 지웠거나(트레이너 행을 잠근다) 퇴사 처리된 경우. 결제 없는 신청(무료 체험)으로 본다
        // 결제 상품은 토스 승인 뒤에 잠그고 다시 확인해서 막히면 결제를 취소한다 (PtBookingPaymentsTest)
        $changes = [
            '퇴사 처리' => fn (CenterTrainer $centerTrainer) => $centerTrainer->update(['status' => CenterTrainerStatus::RESIGNED]),
            '근무 센터 삭제' => fn (CenterTrainer $centerTrainer) => $centerTrainer->delete(),
        ];

        foreach ($changes as $label => $change) {
            $centerTrainer = CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->firstOrFail();
            $centerTrainer->update(['status' => CenterTrainerStatus::ACTIVE]);
            $this->changeWhenLocked($this->kimMinsu, fn () => $change($centerTrainer));

            $this->storeBooking(['pt_product_id' => $this->trial->id])->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        }

        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_고르지_않았으면_예약을_신청할_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->storeBooking()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_형식이_틀린_값으로_예약을_신청할_수_없다()
    {
        $invalidValues = [
            ['pt_product_id' => null],
            ['pt_ticket_id' => $this->summerTicket->id],
            ['start_time' => '8:00'],
            ['date' => '2026/05/14'],
            ['purposes' => ['YOGA']],
            ['purposes' => [PtPurpose::DIET, PtPurpose::DIET]],
            ['description' => str_repeat('가', 201)],
            ['cancel_policy' => null],
            ['cancel_policy' => 'SAME_DAY'],
            ['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => '세 시간'],
        ];

        foreach ($invalidValues as $data) {
            $this->storeBooking($data)->assertStatus(422);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_예약_신청_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('post', '/api/pt-bookings', ['trainer_id' => $this->kimMinsu->id])
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_내_신청내역을_조회할_수_있다()
    {
        // 모든 상태, 최근에 신청한 것부터
        $rejected = $this->createBooking(['status' => PtBookingStatus::REJECTED, 'created_at' => '2026-05-08 10:00:00']);
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-11 10:00:00'], '2026-05-15 08:00:00');
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:59:00']);
        // 다른 회원 신청, 내 다른 센터 명부 행의 신청은 나오지 않는다
        $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id]);
        $seolleungRow = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createBooking(['center_user_id' => $seolleungRow->id]);

        $response = $this->actingAs($this->user)->json('get', '/api/pt-bookings', ['per_page' => 2])->assertStatus(200);

        $this->assertEquals([$pending->id, $accepted->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 3);
        $this->assertEquals([$rejected->id], collect($this->json('get', '/api/pt-bookings', ['per_page' => 2, 'page' => 2])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청한_트레이너를_조회할_수_있다()
    {
        // 카드 "김민수 트레이너". 탈퇴한 트레이너도 비지 않는다. 회원에게 트레이너 연락처는 내려주지 않는다
        $this->createBooking(['created_at' => '2026-05-13 09:00:00']);
        $withdrawnTrainer = $this->createTrainer('박서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createBooking(['trainer_id' => $withdrawnTrainer->id, 'status' => PtBookingStatus::REJECTED, 'created_at' => '2026-05-12 09:00:00']);
        $withdrawnTrainer->delete();

        $rows = $this->actingAs($this->user)->json('get', '/api/pt-bookings')->assertStatus(200)->json('data');

        $this->assertEquals([$this->kimMinsu->id, $withdrawnTrainer->id], collect($rows)->pluck('trainer.id')->all());
        $this->assertEquals(['김민수', '박서연'], collect($rows)->pluck('trainer.name')->all());
        $this->assertNotNull($rows[1]['trainer']['deleted_at']);
        $this->assertArrayNotHasKey('contact', $rows[0]['trainer']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대기_중인_신청을_취소할_수_있다()
    {
        $this->fakeFcm();
        $ptBooking = $this->createBooking();
        $this->assertNotContains('08:00', $this->getThursdaySlots());

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::CANCELED)
            ->assertJsonPath('data.canceled_at', '2026-05-13 10:00:00');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::CANCELED, 'canceled_at' => '2026-05-13 10:00:00']);
        // 그 시각이 다시 열린다
        $this->assertContains('08:00', $this->getThursdaySlots());

        // 트레이너에게 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_CANCELED)->sole();
        $this->assertEquals(
            [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id, '이지훈', 'PT 예약 신청을 취소했어요', $ptBooking->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );

        // 헬스장을 바꾼 뒤에도 이전 센터 명부 행의 신청을 취소한다
        $otherCenterBooking = $this->createBooking([], '2026-05-15 08:00:00');
        $this->user->update(['center_id' => $this->seolleung->id]);
        $this->json('patch', "/api/pt-bookings/{$otherCenterBooking->id}/cancel")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대기_중이거나_승인된_신청이_아니면_취소할_수_없다()
    {
        foreach ([PtBookingStatus::REJECTED, PtBookingStatus::CANCELED] as $status) {
            $ptBooking = $this->createBooking(['status' => $status]);

            $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
                ->assertStatus(403)
                ->assertJsonPath('message', '대기 중이거나 승인된 신청만 취소할 수 있습니다.');
            $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => $status, 'canceled_at' => null]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대기_중으로_보고_누른_취소는_그사이_승인된_예약을_취소하지_않는다()
    {
        $ptBooking = $this->createAcceptedBooking(['responded_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel", ['only_pending' => true])->assertStatus(403);
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::ACCEPTED]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_승인된_신청을_수업_24시간_전에_취소하면_이용권_횟수를_돌려받는다()
    {
        $this->fakeFcm();
        // 모레(금) 08:00 수업은 지금(수 10:00)부터 46시간 뒤라 제때 취소다. 완료 12회와 이 예정 수업으로 남은 횟수는 17이다
        $ptBooking = $this->createAcceptedBooking(['responded_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');
        $lesson = $ptBooking->lesson;
        $this->assertEquals(17, $this->summerTicket->getRemainingCount());

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::CANCELED)
            ->assertJsonPath('data.canceled_at', '2026-05-13 10:00:00');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::CANCELED, 'canceled_at' => '2026-05-13 10:00:00']);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
        // 횟수가 돌아오고 그 시각이 다시 열린다
        $this->assertEquals(18, $this->summerTicket->fresh()->getRemainingCount());
        $this->assertEquals(18, $this->getOptions()->assertStatus(200)->json('data.pt_tickets.0.remaining_count'));
        $fridaySlots = $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities/slots", ['pt_ticket_id' => $this->summerTicket->id])->json('data.2.slots');
        $this->assertContains('08:00', $fridaySlots);

        // 트레이너에게 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_CANCELED)->sole();
        $this->assertEquals(
            [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id, '이지훈', 'PT 예약을 취소했어요', $ptBooking->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );

        // 트레이너 응답 완료 목록에는 승인한 뒤 취소된 신청으로 남고 회차는 그 수업 회차다
        $responded = $this->getTrainerBookings(1)->assertStatus(200)->json('data');
        $this->assertEquals([[$ptBooking->id, PtBookingStatus::CANCELED, $lesson->round]], collect($responded)->map(fn (array $row) => [$row['id'], $row['status'], $row['round']])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_취소_기준이_없는_승인된_신청을_수업_24시간_안에_취소하면_그_수업을_쓴_것으로_센다()
    {
        $lateBooking = $this->createAcceptedBooking(['cancel_policy' => null], '2026-05-14 10:00:00');
        $timelyBooking = $this->createAcceptedBooking(['cancel_policy' => null], '2026-05-14 11:00:00');

        $this->travelTo(Carbon::parse('2026-05-13 10:59:59'));
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$timelyBooking->id}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $timelyBooking->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$lateBooking->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::CANCELED);
        $this->assertDatabaseHas('lessons', ['id' => $lateBooking->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 1]);

        // 완료 12회 + 늦게 취소한 1회를 쓴 것으로 세어 남은 횟수는 17이다. 늦게 취소한 시각도 트레이너에게는 다시 열린다
        $this->assertEquals(17, $this->summerTicket->fresh()->getRemainingCount());
        $this->assertEquals(17, $this->getOptions()->assertStatus(200)->json('data.pt_tickets.0.remaining_count'));
        $this->assertContains('10:00', $this->getThursdaySlots());

        // 1회권을 늦게 취소하면 남은 횟수가 없어 예약 옵션 다회권 보유에서 빠지고, 다음 수업 회차는 늦은 취소를 센다
        $singleTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => '1회 PT권', 'lesson_count' => 1]);
        $singleBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $singleTicket->id, 'status' => PtBookingStatus::ACCEPTED, 'cancel_policy' => null], '2026-05-14 09:00:00');
        Lesson::factory()->for($singleTicket)->create(['pt_booking_id' => $singleBooking->id, 'scheduled_started_at' => '2026-05-14 09:00:00', 'scheduled_ended_at' => '2026-05-14 10:00:00']);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$singleBooking->id}/cancel")->assertStatus(200);

        $this->assertEquals([$this->summerTicket->id], collect($this->getOptions()->json('data.pt_tickets'))->pluck('id')->all());
        $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id], '2026-05-15 08:00:00');
        $this->assertEquals([14], collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('round')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_승인된_신청을_제때_취소하면_뒤_회차가_하나씩_당겨진다()
    {
        /*
         * 다음 수업 회차는 횟수를 쓴 수업 수 + 1 이라, 제때 취소한 수업보다 회차가 큰 수업을 그대로 두면 다음에 수락한 수업과 회차가 겹친다.
         * 1회차 완료, 2회차 예정(금 08:00, 취소할 수업), 3회차 완료(시작 순서와 회차 순서가 다를 수 있다), 4회차 예정, 5회차 늦은 취소, 회차 4 인 제때 취소 수업이 있다
         */
        $ptTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => 'PT 10회', 'lesson_count' => 10]);
        $first = Lesson::factory()->for($ptTicket)->completed()->create(['round' => 1]);
        $canceling = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id, 'status' => PtBookingStatus::ACCEPTED, 'responded_at' => '2026-05-12 09:00:00'], '2026-05-15 08:00:00');
        $cancelingLesson = $this->createLesson($ptTicket, '2026-05-15 08:00:00');
        $cancelingLesson->update(['pt_booking_id' => $canceling->id, 'round' => 2]);
        $third = Lesson::factory()->for($ptTicket)->completed()->create(['round' => 3]);
        $fourth = $this->createLesson($ptTicket, '2026-05-15 10:00:00');
        $fourth->update(['round' => 4]);
        $fifth = Lesson::factory()->for($ptTicket)->lateCanceled()->create(['round' => 5]);
        $earlierCanceled = Lesson::factory()->for($ptTicket)->canceled()->create(['round' => 4]);

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$canceling->id}/cancel")->assertStatus(200);

        // 횟수를 쓴 수업만 당긴다. 취소한 수업과 전에 제때 취소한 수업은 회차를 그대로 둔다
        $roundsOf = fn () => collect([$first, $cancelingLesson, $third, $fourth, $fifth, $earlierCanceled])->map(fn (Lesson $lesson) => $lesson->fresh()->round)->all();
        $this->assertEquals([1, 2, 2, 3, 4, 4], $roundsOf());

        // 다음 신청은 5회차이고 수락하면 횟수를 쓴 수업의 회차가 겹치지 않는다
        $nextBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id], '2026-05-14 09:00:00');
        $this->assertEquals([5], collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('round')->all());
        $this->accept($nextBooking)->assertStatus(200);
        $usedRounds = $ptTicket->lessons()->usesTicket()->orderBy('round')->pluck('round')->all();
        $this->assertEquals([1, 2, 3, 4, 5], $usedRounds);

        $lateBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id, 'status' => PtBookingStatus::ACCEPTED, 'responded_at' => '2026-05-12 09:00:00', 'cancel_policy' => null], '2026-05-14 08:00:00');
        $lateLesson = $this->createLesson($ptTicket, '2026-05-14 08:00:00');
        $lateLesson->update(['pt_booking_id' => $lateBooking->id, 'round' => 6]);
        $seventh = $this->createLesson($ptTicket, '2026-05-15 11:00:00');
        $seventh->update(['round' => 7]);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$lateBooking->id}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $lateLesson->id, 'is_late_canceled' => 1]);
        $this->assertEquals([6, 7], [$lateLesson->fresh()->round, $seventh->fresh()->round]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_휴대폰_번호로_무료_체험을_받은_적이_있으면_다시_가입해도_무료_체험을_받을_수_없다()
    {
        // 탈퇴한 예전 계정의 강남점 명부 행(지운 행)이 같은 번호로 무료 체험을 받았다. 탈퇴 7일 뒤 다시 가입해 새 명부 행이 생겨도 번호로 묶어 쓴 것으로 센다 (사용자 지시 11-22, 정해야할것 정책-4)
        $oldUser = User::factory()->create(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $oldCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $oldUser->id, 'contact' => $this->leeJihoon->contact]);
        $this->createTicket($oldCenterUser, $this->kimMinsu, ['type' => PtProductType::TRIAL, 'name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0]);
        $oldCenterUser->delete();
        $oldUser->delete();

        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'date' => '2026-05-15', 'start_time' => '09:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');

        // 다른 센터에서 받은 무료 체험은 세지 않는다 (무료 체험은 센터마다 1회, 정책-4)
        $oldCenterUser->forceFill(['center_id' => $this->seolleung->id])->save();
        $this->assertEquals([$this->trial->id], collect($this->getOptions()->assertStatus(200)->json('data.trial_products'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_휴대폰_번호의_다른_명부_행에_무료_체험_대기_신청이_있으면_무료_체험을_신청할_수_없다()
    {
        $otherCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'contact' => $this->leeJihoon->contact]);
        $this->createBooking(['center_user_id' => $otherCenterUser->id, 'pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험'], '2026-05-15 10:00:00');

        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_취소한_무료_체험은_이용권을_지워도_다시_신청할_수_없다()
    {
        // 상품 신청 수락으로 만든 무료 체험 수업을 관리자가 취소하고 이용권을 지웠다. 회원이 제때 취소해 돌려준 것이 아니라 무료 체험을 쓴 것으로 센다 (정해야할것 07-17)
        $trialBooking = $this->createBooking(['pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험'], '2026-05-15 08:00:00');
        $this->accept($trialBooking)->assertStatus(200);
        $trialTicket = PtTicket::query()->where('type', PtProductType::TRIAL)->sole();
        $lesson = Lesson::query()->where('pt_booking_id', $trialBooking->id)->sole();

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::CANCELED,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200);
        $this->json('delete', '/api/admin/pt-tickets', ['ids' => [$trialTicket->id]])->assertStatus(200);
        $this->assertSoftDeleted($trialTicket);

        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'date' => '2026-05-15', 'start_time' => '09:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_등록한_무료_체험권은_지워도_다시_신청할_수_없다()
    {
        // 대표가 등록한 체험권(상품 신청을 수락해 만든 것이 아닌 이용권)으로 한 수업을 회원이 제때 취소했다. 이용권은 돌려주지 않고, 그 뒤 관리자가 지워도 무료 체험을 쓴 것으로 센다
        $trialTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['type' => PtProductType::TRIAL, 'name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0]);
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $trialTicket->id, 'status' => PtBookingStatus::ACCEPTED, 'responded_at' => '2026-05-12 09:00:00'], '2026-05-15 08:00:00');
        $this->createLesson($trialTicket, '2026-05-15 08:00:00')->update(['pt_booking_id' => $ptBooking->id]);

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);
        $this->assertNotSoftDeleted($trialTicket);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-tickets', ['ids' => [$trialTicket->id]])->assertStatus(200);

        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'date' => '2026-05-15', 'start_time' => '09:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_승인된_무료_체험을_수업_24시간_전에_취소하면_무료_체험을_다시_신청할_수_있다()
    {
        // 수락 API 로 무료 체험 이용권과 수업을 만든다 (모레 금 08:00)
        $trialBooking = $this->createBooking(['pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험'], '2026-05-15 08:00:00');
        $this->accept($trialBooking)->assertStatus(200);
        $trialTicket = PtTicket::query()->where('type', PtProductType::TRIAL)->sole();
        $this->assertEquals([], $this->getOptions()->json('data.trial_products'));

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$trialBooking->id}/cancel")->assertStatus(200);

        // 무료 체험 이용권을 돌려줘(지운다) 다회권 보유에서 빠지고 트레이너 등록 상품 묶음에 무료 체험이 다시 나온다
        $this->assertSoftDeleted($trialTicket);
        $options = $this->getOptions()->assertStatus(200)->json('data');
        $this->assertEquals([$this->trial->id], collect($options['trial_products'])->pluck('id')->all());
        $this->assertNotContains($trialTicket->id, collect($options['pt_tickets'])->pluck('id')->all());

        // 다시 신청하고 트레이너가 수락할 수 있다
        $retryId = $this->storeBooking(['pt_product_id' => $this->trial->id, 'date' => '2026-05-15', 'start_time' => '09:00'])->assertStatus(200)->json('data.id');
        $this->accept(PtBooking::query()->findOrFail($retryId))->assertStatus(200);
        $this->assertEquals(1, PtTicket::query()->where('type', PtProductType::TRIAL)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_취소_기준이_없는_승인된_무료_체험을_수업_24시간_안에_취소하면_무료_체험을_다시_신청할_수_없다()
    {
        $trialBooking = $this->createBooking(['pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험', 'cancel_policy' => null], '2026-05-14 09:00:00');
        $this->accept($trialBooking)->assertStatus(200);
        $trialTicket = PtTicket::query()->where('type', PtProductType::TRIAL)->sole();

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$trialBooking->id}/cancel")->assertStatus(200);

        // 늦은 취소는 무료 체험을 쓴 것으로 남는다. 이용권은 지우지 않고 남은 횟수가 0 이다
        $this->assertNotSoftDeleted($trialTicket);
        $this->assertEquals(0, $trialTicket->fresh()->getRemainingCount());
        $this->assertEquals([], $this->getOptions()->assertStatus(200)->json('data.trial_products'));
        $this->storeBooking(['pt_product_id' => $this->trial->id, 'date' => '2026-05-15'])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');
        $this->assertEquals(1, PtBooking::query()->where('pt_product_id', $this->trial->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_늦은_취소_표시를_지우면_무료_체험을_다시_신청할_수_있다()
    {
        $trialBooking = $this->createBooking(['pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험', 'cancel_policy' => null], '2026-05-14 09:00:00');
        $this->accept($trialBooking)->assertStatus(200);
        $trialTicket = PtTicket::query()->where('type', PtProductType::TRIAL)->sole();
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$trialBooking->id}/cancel")->assertStatus(200);
        $lesson = Lesson::query()->where('pt_booking_id', $trialBooking->id)->sole();
        $this->assertEquals(1, $lesson->is_late_canceled);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::CANCELED,
            'is_late_canceled' => 0,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200);

        $this->assertSoftDeleted($trialTicket);
        $this->assertEquals([$this->trial->id], collect($this->getOptions()->assertStatus(200)->json('data.trial_products'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_시작했거나_끝난_수업의_신청은_취소할_수_없다()
    {
        // 진행 중, 완료, 환불로 취소된 수업과 예정 시각이 지난 예정 수업
        $cases = [
            [LessonStatus::IN_PROGRESS, '2026-05-13 09:30:00'],
            [LessonStatus::COMPLETED, '2026-05-12 08:00:00'],
            [LessonStatus::CANCELED, '2026-05-15 08:00:00'],
            [LessonStatus::SCHEDULED, '2026-05-13 09:00:00'],
        ];

        foreach ($cases as [$lessonStatus, $scheduledStartedAt]) {
            $ptBooking = $this->createAcceptedBooking([], $scheduledStartedAt);
            $ptBooking->lesson->update(['status' => $lessonStatus]);

            $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
                ->assertStatus(403)
                ->assertJsonPath('message', '시작 전인 수업만 취소할 수 있습니다.');
            $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::ACCEPTED, 'canceled_at' => null]);
            $this->assertDatabaseHas('lessons', ['id' => $ptBooking->lesson->id, 'status' => $lessonStatus, 'is_late_canceled' => 0]);
        }

        $this->assertEquals(0, Notification::query()->where('type', '!=', NotificationType::LESSON_CONFIRM_REQUESTED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남의_신청을_취소할_수_없다()
    {
        $ptBooking = $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id]);

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('message', '내 신청만 취소할 수 있습니다.');
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청을_바꾸거나_취소할_수_있는지와_취소_불이익을_조회할_수_있다()
    {
        // 지금은 수 10:00. 신청 24시간 안 한 번, 시작 전 대기 신청이나 예정 수업만 바꾼다. 승인된 수업을 시작 24시간 안에 취소하면 불이익이다
        // 신청내역은 최근에 신청한 것부터다
        $expected = [
            [$this->createBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-14 08:00:00')->id, 1, 1, 0],
            // 이미 한 번 바꿨다
            [$this->createBooking(['created_at' => '2026-05-13 08:00:00', 'rescheduled_at' => '2026-05-13 08:30:00'], '2026-05-15 10:00:00')->id, 0, 1, 0],
            // 예약 시각이 지난 대기 신청은 바꾸지 못하고 취소는 된다
            [$this->createBooking(['created_at' => '2026-05-13 07:00:00'], '2026-05-13 09:00:00')->id, 0, 1, 0],
            // 승인됐고 수업이 24시간 뒤다
            [$this->createAcceptedBooking(['created_at' => '2026-05-13 06:00:00'], '2026-05-15 08:00:00')->id, 1, 1, 0],
            [$this->createAcceptedBooking(['created_at' => '2026-05-13 05:00:00', 'cancel_policy' => null], '2026-05-14 10:00:00')->id, 0, 1, 1],
            [$this->createAcceptedBooking(['created_at' => '2026-05-13 04:30:00'], '2026-05-13 11:00:00')->id, 0, 0, 0],
            [$this->createBooking(['status' => PtBookingStatus::REJECTED, 'created_at' => '2026-05-13 04:00:00'])->id, 0, 0, 0],
            [$this->createBooking(['status' => PtBookingStatus::CANCELED, 'created_at' => '2026-05-13 03:00:00'])->id, 0, 0, 0],
        ];
        // 승인됐고 수업이 진행 중이다
        $inProgress = $this->createAcceptedBooking(['created_at' => '2026-05-13 02:00:00'], '2026-05-13 09:30:00');
        $inProgress->lesson->update(['status' => LessonStatus::IN_PROGRESS]);
        $expected[] = [$inProgress->id, 0, 0, 0];
        // 신청한 지 24시간이 지났다. 대기 신청 취소는 그대로 된다
        $expected[] = [$this->createBooking(['created_at' => '2026-05-12 09:59:59'], '2026-05-14 09:00:00')->id, 0, 1, 0];

        $rows = $this->actingAs($this->user)->json('get', '/api/pt-bookings', ['per_page' => 20])->assertStatus(200)->json('data');

        $this->assertEquals($expected, collect($rows)->map(fn (array $row) => [$row['id'], $row['is_reschedulable'], $row['is_cancelable'], $row['is_cancel_penalized']])->all());

        // 트레이너, 관리자 응답에는 넣지 않는다
        $this->assertArrayNotHasKey('is_reschedulable', $this->getTrainerBookings(0)->json('data.0'));
        $this->assertArrayNotHasKey('is_cancelable', $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/pt-bookings')->json('data.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_예약_변경이_막힌_신청은_바꿀_수_없는_것으로_조회된다()
    {
        /*
         * 예약 변경과 그 시간 칸이 막는 신청은 신청내역에서도 바꿀 수 없다 (같은 판정 PtBooking::getRescheduleRejectedMessage, 정해야할것 07-18). 취소는 된다.
         * 휴직, 강남점 퇴사(선릉점은 활동중), 탈퇴한 트레이너, 환불했거나 지운 이용권의 신청이다. 모두 신청 24시간 안이고 시작 전인 대기 신청이다
         */
        $onLeave = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resigned = $this->createTrainer('정도윤', [$this->gangnam->id => CenterTrainerStatus::RESIGNED, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $withdrawn = $this->createTrainer('최유리', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $refundedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $deletedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $ticketBooking = fn (PtTicket $ptTicket) => ['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id];

        $bookable = $this->createBooking(['created_at' => '2026-05-13 09:50:00']);
        $expected = [
            [$bookable->id, 1, 1],
            [$this->createBooking(['trainer_id' => $onLeave->id, 'created_at' => '2026-05-13 09:40:00'])->id, 0, 1],
            [$this->createBooking(['trainer_id' => $resigned->id, 'created_at' => '2026-05-13 09:30:00'])->id, 0, 1],
            [$this->createBooking(['trainer_id' => $withdrawn->id, 'created_at' => '2026-05-13 09:20:00'])->id, 0, 1],
            [$this->createBooking(['created_at' => '2026-05-13 09:10:00', ...$ticketBooking($refundedTicket)], '2026-05-15 08:00:00')->id, 0, 1],
            [$this->createBooking(['created_at' => '2026-05-13 09:00:00', ...$ticketBooking($deletedTicket)], '2026-05-15 09:00:00')->id, 0, 1],
        ];
        $withdrawn->delete();
        $refundedTicket->update(['refunded_at' => '2026-05-13 09:30:00']);
        $deletedTicket->delete();

        $rows = $this->actingAs($this->user)->json('get', '/api/pt-bookings')->assertStatus(200)->json('data');

        $this->assertEquals($expected, collect($rows)->map(fn (array $row) => [$row['id'], $row['is_reschedulable'], $row['is_cancelable']])->all());

        // 대표가 명부에서 지운 신청은 신청내역(지금 센터 명부 행)에 없어 신청 한 건으로 본다
        $this->leeJihoon->delete();
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$bookable->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.is_cancelable', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청을_바꿀_수_있는지는_신청_수와_상관없이_같은_수의_쿼리로_읽는다()
    {
        // 바꿀 수 있는지가 명부 행, 이용권, 트레이너 소속까지 봐서 신청마다 묻지 않게 같이 읽는다. 이용권이 다른 신청 24시간 안 대기 신청이다
        $countQueries = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $isReschedulables = collect($this->actingAs($this->user)->json('get', '/api/pt-bookings')->assertStatus(200)->json('data'))->pluck('is_reschedulable')->unique()->all();
            DB::disableQueryLog();

            $this->assertEquals([1], $isReschedulables);

            return count(DB::getQueryLog());
        };
        $createTicketBooking = function (string $scheduledStartedAt) {
            $ptTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
            $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id, 'created_at' => '2026-05-13 09:00:00'], $scheduledStartedAt);
        };

        $createTicketBooking('2026-05-14 08:00:00');
        $oneBookingQueryCount = $countQueries();
        $createTicketBooking('2026-05-14 09:00:00');
        $createTicketBooking('2026-05-14 10:00:00');

        $this->assertEquals($oneBookingQueryCount, $countQueries());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_경로의_신청에는_명부_행과_회차를_넣지_않는다()
    {
        // 카드와 예약 변경 화면은 트레이너만 쓴다. 바꿀 수 있는지를 보느라 명부 행, 이용권을 읽어도 center_user, round 를 넣지 않는다
        // 장소(center)는 읽어 둔 응답에 넣고, 신청 한 건(예약 상세, 예약 관리, 예약 취소 화면)은 늘 읽는다
        $this->fakeFcm();
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:00:00', 'pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id]);
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');

        $responses = [
            '신청내역' => $this->actingAs($this->user)->json('get', '/api/pt-bookings')->assertStatus(200)->json('data.0'),
            '신청 한 건' => $this->json('get', "/api/pt-bookings/{$pending->id}")->assertStatus(200)->json('data'),
            '신청' => $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'date' => '2026-05-14', 'start_time' => '10:00'])->assertStatus(200)->json('data'),
            '변경' => $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200)->json('data'),
            '취소' => $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$accepted->id}/cancel")->assertStatus(200)->json('data'),
        ];

        foreach ($responses as $label => $data) {
            foreach (['center_user', 'round'] as $key) {
                $this->assertArrayNotHasKey($key, $data, "{$label} {$key}");
            }

            if ($label === '신청 한 건') {
                $this->assertEquals('스트롱핏 강남점', $data['center']['name']);
            }

            $this->assertArrayHasKey('is_reschedulable', $data, $label);
        }

        // 트레이너 목록에는 그대로 있다
        $trainerRow = $this->getTrainerBookings(0)->assertStatus(200)->json('data.0');
        $this->assertEquals(['이지훈', '스트롱핏 강남점'], [$trainerRow['center_user']['name'], $trainerRow['center']['name']]);
        $this->assertArrayHasKey('round', $trainerRow);
    }

    private function reschedule(PtBooking $ptBooking, string $date, string $startTime)
    {
        return $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/reschedule", ['date' => $date, 'start_time' => $startTime]);
    }

    // 바꾸지 않은 신청 (시각, 변경 시각, 상태)
    private function assertNotRescheduled(PtBooking $ptBooking): void
    {
        $this->assertDatabaseHas('pt_bookings', [
            'id' => $ptBooking->id,
            'scheduled_started_at' => $ptBooking->scheduled_started_at,
            'scheduled_ended_at' => $ptBooking->scheduled_ended_at,
            'rescheduled_at' => $ptBooking->rescheduled_at,
            'status' => $ptBooking->status,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대기_중인_신청의_시간을_바꿀_수_있다()
    {
        $this->fakeFcm();
        $ptBooking = $this->createBooking(['created_at' => '2026-05-13 09:00:00']);

        $this->reschedule($ptBooking, '2026-05-14', '10:00')
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::PENDING)
            ->assertJsonPath('data.scheduled_started_at', '2026-05-14 10:00:00')
            ->assertJsonPath('data.scheduled_ended_at', '2026-05-14 11:00:00')
            ->assertJsonPath('data.rescheduled_at', '2026-05-13 10:00:00')
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.is_cancelable', 1);

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING, 'scheduled_started_at' => '2026-05-14 10:00:00', 'rescheduled_at' => '2026-05-13 10:00:00']);
        // 예전 시각이 열리고 새 시각이 막힌다
        $this->assertEquals(['08:00', '09:00', '11:00'], $this->getThursdaySlots());

        // 트레이너에게 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_RESCHEDULED)->sole();
        $this->assertEquals(
            [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id, '이지훈', 'PT 예약 시간을 바꿨어요', $ptBooking->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );

        // 헬스장을 바꾼 뒤에도 이전 센터 명부 행의 신청을 바꾼다 (그 신청의 센터 가능시간으로 본다)
        $otherCenterBooking = $this->createBooking([], '2026-05-15 08:00:00');
        $this->user->update(['center_id' => $this->seolleung->id]);
        $this->reschedule($otherCenterBooking, '2026-05-15', '09:00')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_승인된_신청의_시간을_바꾸면_수업도_같이_옮겨진다()
    {
        // 수업(목 11:00)이 24시간 뒤라 바꿀 수 있다
        $ptBooking = $this->createAcceptedBooking(['responded_at' => '2026-05-13 09:00:00'], '2026-05-14 11:00:00');
        $lesson = $ptBooking->lesson;

        $this->reschedule($ptBooking, '2026-05-15', '11:00')
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::ACCEPTED)
            ->assertJsonPath('data.scheduled_started_at', '2026-05-15 11:00:00');

        // 승인 그대로, 수업은 같은 회차와 이용권으로 새 시각에 예정이다
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::ACCEPTED, 'responded_at' => '2026-05-13 09:00:00', 'scheduled_started_at' => '2026-05-15 11:00:00']);
        $this->assertDatabaseHas('lessons', [
            'id' => $lesson->id,
            'status' => LessonStatus::SCHEDULED,
            'round' => $lesson->round,
            'pt_ticket_id' => $this->summerTicket->id,
            'scheduled_started_at' => '2026-05-15 11:00:00',
            'scheduled_ended_at' => '2026-05-15 12:00:00',
        ]);
        $this->assertEquals(17, $this->summerTicket->fresh()->getRemainingCount());
        // 트레이너 주간 일정의 마감 칸도 옮겨진다
        $lessons = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/availabilities')->assertStatus(200)->json('data.lessons');
        $this->assertEquals(['2026-05-15 11:00:00'], collect($lessons)->where('id', $lesson->id)->pluck('scheduled_started_at')->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_시작_30분_안의_시간으로_예약을_옮길_수_없다()
    {
        // 10:00 에 승인된 목 11:00 수업을 10:35 에 오늘 11:00 으로 옮긴다. 시작 25분 전에 옮긴 수업이라 "30분 전" 문구가 맞지 않는다
        $ptBooking = $this->createAcceptedBooking([], '2026-05-14 11:00:00');
        $this->travelTo(Carbon::parse('2026-05-13 10:35:00'));
        $this->reschedule($ptBooking, '2026-05-13', '11:00')->assertStatus(403)->assertJsonPath('message', PtBooking::NOT_FREE_TIME_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_신청이_차지한_칸과_겹치는_시간으로_바꿀_수_있다()
    {
        // 08:00 ~ 10:00 신청과 수업을 09:00 ~ 11:00 으로 옮긴다. 자기 신청과 자기 수업이 차지한 칸은 빈 것으로 본다
        $pending = $this->createBooking(['lesson_minutes' => 120]);
        $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200)->assertJsonPath('data.scheduled_ended_at', '2026-05-14 11:00:00');

        $accepted = $this->createAcceptedBooking([], '2026-05-15 08:00:00');
        $accepted->update(['lesson_minutes' => 120, 'scheduled_ended_at' => '2026-05-15 10:00:00']);
        $accepted->lesson->update(['scheduled_ended_at' => '2026-05-15 10:00:00']);
        $this->reschedule($accepted, '2026-05-15', '09:00')->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $accepted->lesson->id, 'scheduled_started_at' => '2026-05-15 09:00:00', 'scheduled_ended_at' => '2026-05-15 11:00:00']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_신청한_지_24시간이_지나면_시간을_바꿀_수_없다()
    {
        // 신청 뒤 24시간 정각까지 바꾼다
        $onBoundary = $this->createBooking(['created_at' => '2026-05-12 10:00:00']);
        $this->reschedule($onBoundary, '2026-05-14', '09:00')->assertStatus(200);

        $expired = $this->createBooking(['created_at' => '2026-05-12 09:59:59'], '2026-05-15 08:00:00');
        $this->reschedule($expired, '2026-05-15', '09:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '예약 후 24시간이 지나 바꿀 수 없습니다.');
        $this->assertNotRescheduled($expired);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_신청_시간을_한_번만_바꿀_수_있다()
    {
        $ptBooking = $this->createBooking(['created_at' => '2026-05-13 09:00:00']);
        $this->reschedule($ptBooking, '2026-05-14', '09:00')->assertStatus(200);
        $ptBooking->refresh();

        $this->reschedule($ptBooking, '2026-05-14', '10:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '예약 변경은 한 번만 할 수 있습니다.');
        $this->assertNotRescheduled($ptBooking);
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::PT_BOOKING_RESCHEDULED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_바꿀_수_없는_상태의_신청은_시간을_바꿀_수_없다()
    {
        foreach ([PtBookingStatus::REJECTED, PtBookingStatus::CANCELED] as $status) {
            $ptBooking = $this->createBooking(['status' => $status]);

            $this->reschedule($ptBooking, '2026-05-14', '09:00')
                ->assertStatus(403)
                ->assertJsonPath('message', '대기 중이거나 승인된 신청만 바꿀 수 있습니다.');
            $this->assertNotRescheduled($ptBooking);
        }

        // 진행 중, 완료, 취소된 수업과 예정 시각이 지난 예정 수업, 예약 시각이 지난 대기 신청
        $rows = [];

        foreach ([LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED, LessonStatus::CANCELED] as $lessonStatus) {
            $ptBooking = $this->createAcceptedBooking([], '2026-05-15 08:00:00');
            $ptBooking->lesson->update(['status' => $lessonStatus]);
            $rows[] = [$ptBooking, $lessonStatus];
        }
        $pastLesson = $this->createAcceptedBooking([], '2026-05-13 09:00:00');
        $rows[] = [$pastLesson, LessonStatus::SCHEDULED];
        $rows[] = [$this->createBooking([], '2026-05-13 09:00:00'), null];

        foreach ($rows as [$ptBooking, $lessonStatus]) {
            $this->reschedule($ptBooking, '2026-05-14', '11:00')
                ->assertStatus(403)
                ->assertJsonPath('message', '시작 전인 예약만 바꿀 수 있습니다.');
            $this->assertNotRescheduled($ptBooking);

            if ($lessonStatus) {
                $this->assertDatabaseHas('lessons', ['id' => $ptBooking->lesson->id, 'status' => $lessonStatus, 'scheduled_started_at' => $ptBooking->lesson->scheduled_started_at]);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_빈_시간이_아니면_신청_시간을_바꿀_수_없다()
    {
        $ptBooking = $this->createBooking();
        // 다른 회원 대기 신청 목 09:00, 다른 센터(선릉점) 수업 목 10:00
        $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id], '2026-05-14 09:00:00');
        $seolleungTicket = $this->createTicket(CenterUser::factory()->create(['center_id' => $this->seolleung->id]), $this->kimMinsu, ['center_id' => $this->seolleung->id]);
        $this->createLesson($seolleungTicket, '2026-05-14 10:00:00');

        foreach ([['2026-05-14', '13:00'], ['2026-05-14', '08:30'], ['2026-05-13', '09:00'], ['2026-05-27', '08:00'], ['2026-05-14', '09:00'], ['2026-05-14', '10:00']] as [$date, $startTime]) {
            $this->reschedule($ptBooking, $date, $startTime)
                ->assertStatus(403)
                ->assertJsonPath('message', '예약할 수 없는 시간입니다. 다른 시간을 골라 주세요.');
        }

        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_시간에_신청한_예약이_있으면_그_시간으로_바꿀_수_없다()
    {
        // 다른 트레이너(이지원)에게 목 09:00 대기 신청이 있다
        $ptBooking = $this->createBooking();
        $this->createBooking(['trainer_id' => $this->leeJiwon->id], '2026-05-14 09:00:00');

        $this->reschedule($ptBooking, '2026-05-14', '09:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '같은 시간에 신청한 예약이 있습니다.');
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다회권_기간_밖의_날짜로_바꿀_수_없다()
    {
        $this->summerTicket->update(['expired_on' => '2026-05-14']);
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id]);

        $this->reschedule($ptBooking, '2026-05-15', '08:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '이용권 기간 밖의 날짜입니다.');
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_예약과_같은_시간으로_바꿀_수_없다()
    {
        $ptBooking = $this->createBooking();

        $this->reschedule($ptBooking, '2026-05-14', '08:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 예약과 같은 시간입니다.');
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약할_수_없게_된_트레이너의_신청은_시간을_바꿀_수_없다()
    {
        $ptBooking = $this->createBooking();
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::ON_LEAVE]);

        $this->reschedule($ptBooking, '2026-05-14', '09:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        $this->assertNotRescheduled($ptBooking);

        // 탈퇴한 트레이너도 같다. 취소는 된다
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::ACTIVE]);
        $this->kimMinsu->delete();
        $this->reschedule($ptBooking, '2026-05-14', '09:00')->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_취소_기준이_없는_승인된_신청의_수업_시작_24시간_안에는_시간을_바꿀_수_없다()
    {
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00', 'cancel_policy' => null], '2026-05-14 10:00:00');
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-14 08:00:00');
        $message = '수업 시작 24시간 이내에는 예약을 바꿀 수 없습니다.';

        // 수업 시작 24시간 전 정각 1초 앞에는 바꿀 수 있다
        $this->travelTo(Carbon::parse('2026-05-13 09:59:59'));
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")->assertStatus(200)->assertJsonPath('data.is_reschedulable', 1);

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.is_cancel_penalized', 1);
        $this->reschedule($accepted, '2026-05-15', '11:00')->assertStatus(403)->assertJsonPath('message', $message);
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}/slots")->assertStatus(403)->assertJsonPath('message', $message);
        $this->assertNotRescheduled($accepted);
        $this->assertDatabaseHas('lessons', ['id' => $accepted->lesson->id, 'scheduled_started_at' => '2026-05-14 10:00:00']);

        // 대기 신청은 24시간 안이어도 바꾼다
        $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200);

        // 바꾸지 못한 승인된 신청을 취소하면 늦은 취소다
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$accepted->id}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $accepted->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부에서_지워진_신청의_시간을_바꿀_수_없다()
    {
        // 수락이 막는 신청(대표가 헬스장 회원 목록에서 지운 명부 행)은 변경과 시간 칸도 막는다
        $ptBooking = $this->createBooking(['created_at' => '2026-05-13 09:00:00']);
        $this->leeJihoon->delete();
        $message = '헬스장 회원 목록에서 삭제되어 예약을 바꿀 수 없습니다.';

        $this->reschedule($ptBooking, '2026-05-14', '09:00')->assertStatus(403)->assertJsonPath('message', $message);
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")->assertStatus(403)->assertJsonPath('message', $message);
        $this->assertNotRescheduled($ptBooking);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_환불했거나_지운_이용권의_신청은_시간을_바꿀_수_없다()
    {
        // 신청 뒤 대표가 환불했거나 지운 이용권은 수락과 같은 문구로 변경과 시간 칸을 막는다
        $refundedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $refundedBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $refundedTicket->id, 'created_at' => '2026-05-13 09:00:00']);
        $refundedTicket->update(['refunded_at' => '2026-05-13 09:30:00']);
        $deletedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $deletedBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $deletedTicket->id, 'created_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');
        $deletedTicket->delete();

        foreach ([[$refundedBooking, '2026-05-14', '환불한 이용권입니다.'], [$deletedBooking, '2026-05-15', '예약할 수 없는 상품입니다.']] as [$ptBooking, $date, $message]) {
            $this->reschedule($ptBooking, $date, '09:00')->assertStatus(403)->assertJsonPath('message', $message);
            $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")->assertStatus(403)->assertJsonPath('message', $message);
            $this->assertNotRescheduled($ptBooking);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남의_신청_시간을_바꿀_수_없다()
    {
        $ptBooking = $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id]);

        $this->reschedule($ptBooking, '2026-05-14', '09:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '내 신청만 바꿀 수 있습니다.');
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")
            ->assertStatus(403)
            ->assertJsonPath('message', '내 신청만 바꿀 수 있습니다.');
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_형식이_틀린_값으로_시간을_바꿀_수_없다()
    {
        $ptBooking = $this->createBooking();

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/reschedule", ['date' => '2026/05/14', 'start_time' => '9시'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'start_time']);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/reschedule")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'start_time']);
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_변경_시간_칸을_조회할_수_있다()
    {
        // 목 08:00 ~ 10:00 신청. 자기 신청이 차지한 칸은 빈 것으로 보고 지금 예약 시각(08:00)은 뺀다
        // 오늘(수)은 지금이 10:00 정각이라 10:00 칸도 지난 시각이고, 11:00 은 120분 수업이 가능시간(12:00) 안에 끝나지 않는다
        $ptBooking = $this->createBooking(['lesson_minutes' => 120]);

        $days = $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")->assertStatus(200)->json('data');

        $this->assertEquals(['2026-05-13', '2026-05-14', '2026-05-15'], collect($days)->take(3)->pluck('date')->all());
        $this->assertEquals([[], ['09:00', '10:00'], ['08:00', '09:00', '10:00']], collect($days)->take(3)->pluck('slots')->all());
        $this->assertCount(14, $days);

        // 바꿀 수 없는 신청은 조회할 수 없다
        $ptBooking->update(['rescheduled_at' => '2026-05-13 09:30:00']);
        $this->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")->assertStatus(403)->assertJsonPath('message', '예약 변경은 한 번만 할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_변경_시간_칸은_다회권_기간_밖의_날짜를_마감으로_준다()
    {
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id]);
        $slotsOn = fn (string $date) => collect($this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}/slots")->assertStatus(200)->json('data'))->firstWhere('date', $date)['slots'];

        // 가능시간은 수, 목, 금이다. 다회권이 6/13 까지면 5/14 와 5/15 모두 칸이 있다
        $this->assertNotEmpty($slotsOn('2026-05-14'));
        $this->assertNotEmpty($slotsOn('2026-05-15'));

        // 다회권이 5/14 에 끝나면 5/15 는 바꿀 수 없는 날이다 (바꾸면 '이용권 기간 밖의 날짜입니다.')
        $this->summerTicket->update(['expired_on' => '2026-05-14']);

        $this->assertNotEmpty($slotsOn('2026-05-14'));
        $this->assertEquals([], $slotsOn('2026-05-15'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_내_신청_한_건을_조회할_수_있다()
    {
        // 예약 상세, 예약 관리, 예약 취소, 일정 변경 화면이 지금 예약(트레이너, 장소, 일시)과 바꾸거나 취소할 수 있는지, 트레이너 예약 정책을 그린다
        $ptBooking = $this->createBooking();

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $ptBooking->id)
            ->assertJsonPath('data.trainer.name', $this->kimMinsu->name)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.scheduled_started_at', $ptBooking->scheduled_started_at)
            ->assertJsonPath('data.is_reschedulable', 1)
            ->assertJsonPath('data.is_cancelable', 1)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::PREVIOUS_DAY)
            ->assertJsonPath('data.cancel_deadline_at', '2026-05-13 23:59:00')
            ->assertJsonPath('data.trainer_allows_reschedule', 1)
            ->assertJsonPath('data.is_start_passed', 0)
            ->assertJsonMissingPath('data.trainer_allows_cancel');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_응답하지_않은_채_예약_시각이_지난_대기_신청을_알_수_있다()
    {
        // 트레이너는 지난 신청을 수락할 수 없어 예약 상세가 '예약 시간이 지났어요' 로 그리고, 회원은 신청을 취소할 수 있다
        $passed = $this->createBooking([], '2026-05-13 09:00:00');
        $upcoming = $this->createBooking([], '2026-05-14 08:00:00');

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$passed->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::PENDING)
            ->assertJsonPath('data.is_start_passed', 1)
            ->assertJsonPath('data.is_cancelable', 1);
        $this->json('get', "/api/pt-bookings/{$upcoming->id}")->assertStatus(200)->assertJsonPath('data.is_start_passed', 0);

        // 신청내역 카드도 같은 값을 받는다
        $bookings = collect($this->json('get', '/api/pt-bookings')->assertStatus(200)->json('data'))->keyBy('id');
        $this->assertEquals([1, 0], [$bookings[$passed->id]['is_start_passed'], $bookings[$upcoming->id]['is_start_passed']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남의_신청을_조회할_수_없다()
    {
        $ptBooking = $this->createBooking(['center_user_id' => $this->createGangnamCenterUser('박지영')->id]);

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '내 신청만 볼 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_예약_변경_API를_쓸_수_없다()
    {
        $ptBooking = $this->createBooking();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/pt-bookings/{$ptBooking->id}/reschedule", ['date' => '2026-05-14', 'start_time' => '09:00'])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->assertNotRescheduled($ptBooking);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예약_변경_설정을_바꿀_수_있다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.trainer_profile.allows_booking_reschedule', 1)
            ->assertJsonMissingPath('data.trainer_profile.allows_booking_cancel');

        $this->json('patch', '/api/trainer/booking-policy', ['allows_booking_reschedule' => 0])
            ->assertStatus(200)
            ->assertJsonPath('data.allows_booking_reschedule', 0);

        $this->assertDatabaseHas('trainer_profiles', ['trainer_id' => $this->kimMinsu->id, 'allows_booking_reschedule' => 0]);
        $this->json('get', '/api/trainer/profile')
            ->assertStatus(200)
            ->assertJsonPath('data.trainer_profile.allows_booking_reschedule', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_값을_빠뜨리거나_형식이_틀린_값으로_예약_변경_설정을_바꿀_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('patch', '/api/trainer/booking-policy', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['allows_booking_reschedule']);
        $this->json('patch', '/api/trainer/booking-policy', ['allows_booking_reschedule' => 'yes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['allows_booking_reschedule']);

        $this->assertDatabaseHas('trainer_profiles', ['trainer_id' => $this->kimMinsu->id, 'allows_booking_reschedule' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_시간_변경을_끄면_확정된_수업의_시간을_바꿀_수_없고_대기_신청은_바꿀_수_있다()
    {
        $this->fakeFcm();
        $this->kimMinsu->trainerProfile->update(['allows_booking_reschedule' => 0]);
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:00:00']);

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.trainer_allows_reschedule', 0);

        $this->reschedule($accepted, '2026-05-15', '10:00')
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::RESCHEDULE_NOT_ALLOWED_MESSAGE);
        $this->assertNotRescheduled($accepted);
        $this->json('get', "/api/pt-bookings/{$accepted->id}/slots")
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::RESCHEDULE_NOT_ALLOWED_MESSAGE);

        // 승인 전 대기 신청은 설정과 상관없이 바꾼다
        $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200);
        $this->assertEquals('2026-05-14 09:00:00', $pending->fresh()->scheduled_started_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업_전날_오후_11시_59분까지_승인된_신청을_차감_없이_취소하고_수업_당일에는_취소할_수_없다()
    {
        // 휴직, 퇴사, 탈퇴한 트레이너의 신청은 바꾸지 못하고 취소만 된다 (정해야할것 07-18). 꺼 둔 설정을 되돌릴 트레이너가 없어도 회원이 취소한다
        $this->fakeFcm();
        $canceledEarly = $this->createAcceptedBooking([], '2026-05-14 06:00:00');
        $keptBooking = $this->createAcceptedBooking([], '2026-05-14 07:00:00');
        $this->assertEquals(16, $this->summerTicket->getRemainingCount());

        $this->travelTo(Carbon::parse('2026-05-13 21:00:00'));
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$canceledEarly->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::PREVIOUS_DAY)
            ->assertJsonPath('data.cancel_hours', null)
            ->assertJsonPath('data.cancel_deadline_at', '2026-05-13 23:59:00')
            ->assertJsonPath('data.is_cancel_deadline_passed', 0)
            ->assertJsonPath('data.is_cancelable', 1)
            ->assertJsonPath('data.is_cancel_penalized', 0);
        $this->json('patch', "/api/pt-bookings/{$canceledEarly->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.canceled_at', '2026-05-13 21:00:00');
        $this->assertDatabaseHas('lessons', ['id' => $canceledEarly->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
        $this->assertEquals(17, $this->summerTicket->fresh()->getRemainingCount());

        $this->travelTo(Carbon::parse('2026-05-13 23:59:59'));
        $this->json('get', "/api/pt-bookings/{$keptBooking->id}")->assertStatus(200)->assertJsonPath('data.is_cancelable', 1);

        $this->travelTo(Carbon::parse('2026-05-14 00:00:00'));
        $this->json('get', "/api/pt-bookings/{$keptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_cancel_deadline_passed', 1)
            ->assertJsonPath('data.is_cancelable', 0)
            ->assertJsonPath('data.is_cancel_penalized', 0);
        $this->json('patch', "/api/pt-bookings/{$keptBooking->id}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_DEADLINE_PASSED_MESSAGE);
        $this->assertDatabaseHas('pt_bookings', ['id' => $keptBooking->id, 'status' => PtBookingStatus::ACCEPTED, 'canceled_at' => null]);
        $this->assertDatabaseHas('lessons', ['id' => $keptBooking->lesson->id, 'status' => LessonStatus::SCHEDULED]);

        $this->assertEquals(17, $this->summerTicket->fresh()->getRemainingCount());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업_시작_N시간_전까지_취소하는_기준의_승인된_신청을_그_시각_전까지만_취소할_수_있다()
    {
        $this->fakeFcm();
        $cancelPolicy = ['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 24];
        $timelyBooking = $this->createAcceptedBooking($cancelPolicy, '2026-05-15 08:00:00');
        $lateBooking = $this->createAcceptedBooking($cancelPolicy, '2026-05-15 09:00:00');

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$timelyBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::HOURS_BEFORE)
            ->assertJsonPath('data.cancel_hours', 24)
            ->assertJsonPath('data.cancel_deadline_at', '2026-05-14 08:00:00');

        $this->travelTo(Carbon::parse('2026-05-14 07:59:59'));
        $this->json('patch', "/api/pt-bookings/{$timelyBooking->id}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $timelyBooking->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);

        $this->travelTo(Carbon::parse('2026-05-14 09:00:00'));
        $this->json('get', "/api/pt-bookings/{$lateBooking->id}")->assertStatus(200)->assertJsonPath('data.is_cancelable', 0);
        $this->json('patch', "/api/pt-bookings/{$lateBooking->id}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_DEADLINE_PASSED_MESSAGE);
        $this->assertDatabaseHas('lessons', ['id' => $lateBooking->lesson->id, 'status' => LessonStatus::SCHEDULED]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_예약_당시_취소_기준의_마감_일시를_조회할_수_있다()
    {
        $pending = $this->createBooking([], '2026-05-15 10:00:00');
        $beforeStart = $this->createAcceptedBooking(['cancel_policy' => PtCancelPolicy::BEFORE_START], '2026-05-15 08:00:00');
        $beforeStart->lesson->update(['scheduled_started_at' => '2026-05-15 11:00:00', 'scheduled_ended_at' => '2026-05-15 12:00:00']);
        $threeHoursBefore = $this->createAcceptedBooking(['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3], '2026-05-14 09:00:00');
        $withoutPolicy = $this->createAcceptedBooking(['cancel_policy' => null], '2026-05-14 11:00:00');

        $deadlineOf = fn (PtBooking $ptBooking) => $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")->assertStatus(200)->json('data.cancel_deadline_at');

        $this->assertEquals('2026-05-14 23:59:00', $deadlineOf($pending));
        $this->assertEquals('2026-05-15 11:00:00', $deadlineOf($beforeStart));
        $this->assertEquals('2026-05-14 06:00:00', $deadlineOf($threeHoursBefore));
        $this->assertNull($deadlineOf($withoutPolicy));

        $this->assertArrayNotHasKey('cancel_deadline_at', $this->getTrainerBookings(0)->json('data.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_예약하면_센터의_취소_기준이_신청에_저장되고_센터가_기준을_바꿔도_이미_한_예약은_그대로다()
    {
        $this->fakeFcm();
        $firstId = $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'date' => '2026-05-14', 'start_time' => '09:00'])->assertStatus(200)->json('data.id');
        $this->assertDatabaseHas('pt_bookings', ['id' => $firstId, 'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'cancel_hours' => null]);

        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 3]);
        // 바뀐 규정은 새로 산 이용권에 붙는다
        $this->summerTicket->update(['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3]);
        $secondId = $this->storeBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'date' => '2026-05-15', 'start_time' => '09:00', 'cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3])->assertStatus(200)->json('data.id');
        $this->assertDatabaseHas('pt_bookings', ['id' => $secondId, 'cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3]);
        $this->assertDatabaseHas('pt_bookings', ['id' => $firstId, 'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'cancel_hours' => null]);

        $first = PtBooking::query()->findOrFail($firstId);
        $second = PtBooking::query()->findOrFail($secondId);
        $this->accept($first)->assertStatus(200);
        $this->accept($second)->assertStatus(200);

        $this->travelTo(Carbon::parse('2026-05-14 08:00:00'));
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$firstId}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_DEADLINE_PASSED_MESSAGE);
        $this->json('get', "/api/pt-bookings/{$secondId}")->assertStatus(200)->assertJsonPath('data.cancel_deadline_at', '2026-05-15 06:00:00');
        $this->json('patch', "/api/pt-bookings/{$secondId}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['pt_booking_id' => $secondId, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_취소_마감이_지난_승인된_신청의_시간을_바꿀_수_없고_대기_신청은_바꾸거나_취소할_수_있다()
    {
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-14 10:00:00');
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-14 08:00:00');

        $this->travelTo(Carbon::parse('2026-05-13 23:59:59'));
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")->assertStatus(200)->assertJsonPath('data.is_reschedulable', 1);

        $this->travelTo(Carbon::parse('2026-05-14 00:00:00'));
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.is_cancelable', 0);
        $this->reschedule($accepted, '2026-05-15', '11:00')->assertStatus(403)->assertJsonPath('message', PtBooking::RESCHEDULE_DEADLINE_PASSED_MESSAGE);
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}/slots")->assertStatus(403)->assertJsonPath('message', PtBooking::RESCHEDULE_DEADLINE_PASSED_MESSAGE);
        $this->assertNotRescheduled($accepted);
        $this->assertDatabaseHas('lessons', ['id' => $accepted->lesson->id, 'scheduled_started_at' => '2026-05-14 10:00:00']);

        $this->json('get', "/api/pt-bookings/{$pending->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_cancel_deadline_passed', 1)
            ->assertJsonPath('data.is_cancelable', 1);
        $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$pending->id}/cancel")->assertStatus(200);
        $this->assertEquals(PtBookingStatus::CANCELED, $pending->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_시간_칸은_칸마다_지금_센터_취소_기준의_마감을_준다()
    {
        $getThursday = fn () => $this->actingAs($this->user)
            ->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities/slots", ['pt_product_id' => $this->singlePt->id])
            ->assertStatus(200)
            ->json('data.1');

        $thursday = $getThursday();
        $this->assertEquals(['2026-05-14', PtCancelPolicy::PREVIOUS_DAY, null], [$thursday['date'], $thursday['cancel_policy'], $thursday['cancel_hours']]);
        $this->assertEquals(['08:00', '09:00', '10:00', '11:00'], $thursday['slots']);
        $this->assertEquals(['start_time' => '08:00', 'cancel_deadline_at' => '2026-05-13 23:59:00', 'is_cancel_deadline_passed' => 0], $thursday['cancel_deadlines'][0]);
        $this->assertEquals($thursday['slots'], collect($thursday['cancel_deadlines'])->pluck('start_time')->all());

        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 24]);
        $thursday = $getThursday();
        $this->assertEquals([PtCancelPolicy::HOURS_BEFORE, 24], [$thursday['cancel_policy'], $thursday['cancel_hours']]);
        $this->assertEquals([
            ['start_time' => '08:00', 'cancel_deadline_at' => '2026-05-13 08:00:00', 'is_cancel_deadline_passed' => 1],
            ['start_time' => '09:00', 'cancel_deadline_at' => '2026-05-13 09:00:00', 'is_cancel_deadline_passed' => 1],
            ['start_time' => '10:00', 'cancel_deadline_at' => '2026-05-13 10:00:00', 'is_cancel_deadline_passed' => 1],
            ['start_time' => '11:00', 'cancel_deadline_at' => '2026-05-13 11:00:00', 'is_cancel_deadline_passed' => 0],
        ], $thursday['cancel_deadlines']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_예약_신청_시트에서_본_취소_기준이_그_사이_바뀌면_신청과_결제_주문을_거절한다()
    {
        $this->fakeFcm();
        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 3]);
        $this->summerTicket->update(['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3]);
        $ticketBooking = ['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'date' => '2026-05-14', 'start_time' => '09:00'];

        $this->storeBooking($ticketBooking)
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_POLICY_CHANGED_MESSAGE);
        $this->storeBooking()
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_POLICY_CHANGED_MESSAGE);
        $this->storeBooking(['cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 24])
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::CANCEL_POLICY_CHANGED_MESSAGE);
        $this->assertEquals(0, PtBooking::query()->count());
        $this->assertEquals(0, PtBookingOrder::query()->count());

        $this->storeBooking([...$ticketBooking, 'cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 3])
            ->assertStatus(200)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::HOURS_BEFORE)
            ->assertJsonPath('data.cancel_hours', 3)
            ->assertJsonPath('data.cancel_deadline_at', '2026-05-14 06:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하는_사이_센터가_취소_기준을_바꿔도_결제_주문_때_본_기준으로_신청한다()
    {
        $this->fakeFcm();
        $orderResponse = $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
        ])->assertStatus(200);
        $this->assertDatabaseHas('pt_booking_orders', ['order_id' => $orderResponse->json('data.order_id'), 'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY, 'cancel_hours' => null]);

        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START]);
        $this->confirmOrder($orderResponse)
            ->assertStatus(200)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::PREVIOUS_DAY)
            ->assertJsonPath('data.cancel_hours', null)
            ->assertJsonPath('data.cancel_deadline_at', '2026-05-13 23:59:00');

        $legacyOrderResponse = $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '10:00',
            'cancel_policy' => PtCancelPolicy::BEFORE_START,
        ])->assertStatus(200);
        PtBookingOrder::query()->where('order_id', $legacyOrderResponse->json('data.order_id'))->update(['cancel_policy' => null]);
        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'booking_cancel_hours' => 3]);
        $this->confirmOrder($legacyOrderResponse)
            ->assertStatus(200)
            ->assertJsonPath('data.cancel_policy', PtCancelPolicy::HOURS_BEFORE)
            ->assertJsonPath('data.cancel_hours', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_변경_시간_칸은_칸마다_예약_당시_취소_기준의_새_마감을_준다()
    {
        $this->gangnam->update(['booking_cancel_policy' => PtCancelPolicy::BEFORE_START]);
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00', 'cancel_policy' => PtCancelPolicy::HOURS_BEFORE, 'cancel_hours' => 24], '2026-05-15 08:00:00');
        $legacy = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00', 'cancel_policy' => null], '2026-05-15 09:00:00');

        $thursday = $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}/slots")->assertStatus(200)->json('data.1');
        $cancelDeadlines = collect($thursday['cancel_deadlines'])->keyBy('start_time');
        $this->assertEquals([PtCancelPolicy::HOURS_BEFORE, 24], [$thursday['cancel_policy'], $thursday['cancel_hours']]);
        $this->assertEquals(['start_time' => '08:00', 'cancel_deadline_at' => '2026-05-13 08:00:00', 'is_cancel_deadline_passed' => 1], $cancelDeadlines['08:00']);
        $this->assertEquals(['start_time' => '11:00', 'cancel_deadline_at' => '2026-05-13 11:00:00', 'is_cancel_deadline_passed' => 0], $cancelDeadlines['11:00']);

        $legacyThursday = $this->json('get', "/api/pt-bookings/{$legacy->id}/slots")->assertStatus(200)->json('data.1');
        $this->assertEquals([null, null, []], [$legacyThursday['cancel_policy'], $legacyThursday['cancel_hours'], $legacyThursday['cancel_deadlines']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_승인된_신청의_수업_상태를_조회할_수_있다()
    {
        // 대표 환불, 관리자 처리로 수업이 취소된 승인 신청은 예약 상세가 수업 상태로 취소된 예약을 그린다. 승인 전 신청은 수업이 없어 null 이다
        $accepted = $this->createAcceptedBooking([], '2026-05-15 08:00:00');
        $accepted->lesson->update(['status' => LessonStatus::CANCELED]);
        $pending = $this->createBooking();

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::ACCEPTED)
            ->assertJsonPath('data.lesson_status', LessonStatus::CANCELED)
            ->assertJsonPath('data.is_cancelable', 0);
        $this->json('get', "/api/pt-bookings/{$pending->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.lesson_status', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_신청_한_건을_조회할_수_있다()
    {
        $ptBooking = $this->createBooking(['created_at' => '2026-05-12 15:00:00', 'purposes' => [PtPurpose::DIET], 'description' => '오늘 무릎이 조금 아파요.']);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/pt-bookings/{$ptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $ptBooking->id)
            ->assertJsonPath('data.status', PtBookingStatus::PENDING)
            ->assertJsonPath('data.center_user.name', '이지훈')
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.product_name', '1회 PT권')
            ->assertJsonPath('data.purposes', [PtPurpose::DIET])
            ->assertJsonPath('data.description', '오늘 무릎이 조금 아파요.')
            ->assertJsonPath('data.is_current_center', 1)
            ->assertJsonPath('data.is_start_passed', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예약_시각이_지난_신청을_조회하면_수락할_수_없는_것을_받는다()
    {
        // 응답 대기 목록에서는 빠지지만 알림을 누르면 열린다. 수락은 '지난 시간은 수락할 수 없습니다.' 로 막힌다
        $ptBooking = $this->createBooking([], '2026-05-13 09:00:00');

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/pt-bookings/{$ptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.is_start_passed', 1);
        $this->accept($ptBooking)
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_아닌_내_신청도_조회하고_수락할_수_있는지를_받는다()
    {
        // 선릉점 신청 알림을 강남점에 있을 때 눌러도 열린다. 수락, 반려는 지금 센터의 신청만 해서 is_current_center 가 0 이다
        $ptBooking = $this->createBooking(['center_id' => $this->seolleung->id]);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/pt-bookings/{$ptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center.name', '짐무드 선릉점')
            ->assertJsonPath('data.is_current_center', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_남의_신청을_조회할_수_없다()
    {
        $ptBooking = $this->createBooking();

        $this->actingAs($this->leeJiwon)->json('get', "/api/trainer/pt-bookings/{$ptBooking->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '내 예약 신청만 볼 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_응답_대기_신청을_조회할_수_있다()
    {
        $older = $this->createBooking(['created_at' => '2026-05-12 09:00:00']);
        $newer = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'created_at' => '2026-05-13 09:00:00'], '2026-05-15 08:00:00');
        // 나오지 않는 신청: 다른 트레이너, 다른 센터, 예약 시각이 지난 대기, 취소, 승인, 반려
        $this->createBooking(['trainer_id' => $this->leeJiwon->id]);
        $this->createBooking(['center_id' => $this->seolleung->id, 'center_user_id' => CenterUser::factory()->create(['center_id' => $this->seolleung->id])->id]);
        $this->createBooking([], '2026-05-13 09:00:00');
        $this->createBooking(['status' => PtBookingStatus::CANCELED]);
        $this->createBooking(['status' => PtBookingStatus::ACCEPTED]);
        $this->createBooking(['status' => PtBookingStatus::REJECTED]);

        $response = $this->getTrainerBookings(0)->assertStatus(200);

        $this->assertEquals([$newer->id, $older->id], collect($response->json('data'))->pluck('id')->all());
        // 03 트레이너 홈 승인 대기 수
        $response->assertJsonPath('meta.total', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_응답_완료_신청을_조회할_수_있다()
    {
        $rejected = $this->createBooking(['status' => PtBookingStatus::REJECTED, 'responded_at' => '2026-05-13 09:00:00']);
        $accepted = $this->createAcceptedBooking(['responded_at' => '2026-05-12 09:00:00'], '2026-05-15 08:00:00');
        // 대기, 취소는 나오지 않는다
        $this->createBooking();
        $this->createBooking(['status' => PtBookingStatus::CANCELED]);

        $rows = $this->getTrainerBookings(1)->assertStatus(200)->json('data');

        $this->assertEquals([$rejected->id, $accepted->id], collect($rows)->pluck('id')->all());
        $this->assertEquals([PtBookingStatus::REJECTED, PtBookingStatus::ACCEPTED], collect($rows)->pluck('status')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청한_회원과_회원_상태를_조회할_수_있다()
    {
        // 이지훈은 살아 있는 이용권이 있는 김민수 담당 회원이라 이용중, 박지영은 이틀 전 이어졌고 완료 수업이 없어 신규, 김민지는 처음 신청해 이어지지 않았고 회원권만 있어 이용중이다
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id, 'created_at' => '2026-01-01 09:00:00']);
        $parkJiyoung = $this->createGangnamCenterUser('박지영');
        $this->createTicket($parkJiyoung, $this->kimMinsu);
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $parkJiyoung->id, 'created_at' => '2026-05-11 09:00:00']);
        $kimMinji = $this->createGangnamCenterUser('김민지');
        Membership::factory()->for($kimMinji)->create(['started_on' => '2026-05-01', 'ended_on' => '2026-08-01']);

        $this->createBooking(['created_at' => '2026-05-13 09:00:00']);
        $this->createBooking(['center_user_id' => $parkJiyoung->id, 'created_at' => '2026-05-13 08:00:00'], '2026-05-14 10:00:00');
        $this->createBooking(['center_user_id' => $kimMinji->id, 'pt_product_id' => $this->trial->id, 'created_at' => '2026-05-13 07:00:00'], '2026-05-15 10:00:00');

        $rows = $this->getTrainerBookings(0)->assertStatus(200)->json('data');

        $this->assertEquals(['이지훈', '박지영', '김민지'], collect($rows)->pluck('center_user.name')->all());
        $this->assertEquals([UserStatus::ACTIVE, UserStatus::NEW, UserStatus::ACTIVE], collect($rows)->pluck('center_user.status')->all());
        // 트레이너에게 회원 연락처는 내려주지 않는다
        $this->assertArrayNotHasKey('contact', $rows[0]['center_user']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_장소를_조회할_수_있다()
    {
        $this->createBooking();

        $this->getTrainerBookings(0)->assertStatus(200)->assertJsonPath('data.0.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회차를_조회할_수_있다()
    {
        // 완료 수업 10회, 취소 수업 1회인 이용권을 쓰는 신청은 11번째, 상품을 고른 신청은 1번째다
        $ptTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['name' => 'PT 20회', 'lesson_count' => 20]);
        Lesson::factory()->count(10)->for($ptTicket)->completed()->create();
        Lesson::factory()->for($ptTicket)->canceled()->create();

        $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id, 'created_at' => '2026-05-13 09:00:00']);
        $this->createBooking(['created_at' => '2026-05-13 08:00:00'], '2026-05-15 08:00:00');

        $this->assertEquals([11, 1], collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('round')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_승인한_신청의_회차는_그_신청으로_생긴_수업의_회차다()
    {
        // 완료 12회 이용권 신청은 13회차 수업, 상품 신청은 새 이용권의 1회차 수업이 생긴다. 응답 완료 목록의 회차가 그 수업 회차와 같다
        $ticketBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'product_name' => '여름맞이 특가 PT 30회권']);
        $productBooking = $this->createBooking([], '2026-05-15 08:00:00');

        foreach ([$ticketBooking, $productBooking] as $ptBooking) {
            $this->accept($ptBooking)->assertStatus(200);
        }

        $rounds = collect($this->getTrainerBookings(1)->assertStatus(200)->json('data'))->pluck('round', 'id');

        $this->assertEquals(13, Lesson::query()->where('pt_booking_id', $ticketBooking->id)->sole()->round);
        $this->assertEquals([13, 1], [$rounds[$ticketBooking->id], $rounds[$productBooking->id]]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청한_회원_상태는_신청_수와_상관없이_같은_수의_쿼리로_읽는다()
    {
        // 신규 판단(이어진 지 7일 안)에서 완료 수업을 회원마다 묻지 않는다
        $createNewUserBooking = function (string $name, string $scheduledStartedAt) {
            $centerUser = $this->createGangnamCenterUser($name);
            $this->createTicket($centerUser, $this->kimMinsu);
            TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id, 'created_at' => '2026-05-12 09:00:00']);
            $this->createBooking(['center_user_id' => $centerUser->id], $scheduledStartedAt);
        };
        $countQueries = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $statuses = collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('center_user.status')->unique()->all();
            DB::disableQueryLog();

            $this->assertEquals([UserStatus::NEW], $statuses);

            return count(DB::getQueryLog());
        };

        $createNewUserBooking('박지영', '2026-05-14 09:00:00');
        $oneBookingQueryCount = $countQueries();
        $createNewUserBooking('김민지', '2026-05-14 10:00:00');
        $createNewUserBooking('이도윤', '2026-05-14 11:00:00');

        $this->assertEquals($oneBookingQueryCount, $countQueries());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_신청_목록을_조회할_수_없다()
    {
        $this->kimMinsu->update(['center_id' => null]);

        $this->getTrainerBookings(0)->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다회권_신청을_수락하면_수업이_생긴다()
    {
        $this->fakeFcm();
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $this->summerTicket->id, 'product_name' => '여름맞이 특가 PT 30회권']);

        $this->accept($ptBooking)
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::ACCEPTED)
            ->assertJsonPath('data.responded_at', '2026-05-13 10:00:00')
            ->assertJsonPath('data.pt_ticket_id', $this->summerTicket->id);

        $lesson = Lesson::query()->where('pt_booking_id', $ptBooking->id)->sole();
        $this->assertEquals(
            [$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, $this->summerTicket->id, 13, '2026-05-14 08:00:00', '2026-05-14 09:00:00', LessonStatus::SCHEDULED],
            [$lesson->center_id, $lesson->center_user_id, $lesson->trainer_id, $lesson->pt_ticket_id, $lesson->round, $lesson->scheduled_started_at, $lesson->scheduled_ended_at, $lesson->status]
        );
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::ACCEPTED, 'responded_at' => '2026-05-13 10:00:00']);
        // 잔여 18회가 17회가 된다
        $this->assertEquals(17, $this->summerTicket->fresh()->getRemainingCount());

        // 회원에게 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_ACCEPTED)->sole();
        $this->assertEquals(
            [$this->user->getMorphClass(), $this->user->id, '김민수 트레이너', 'PT 예약이 승인됐어요', $ptBooking->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상품_신청을_수락하면_이용권과_수업이_생긴다()
    {
        // 신청 뒤 상품을 숨기고 지워도 신청 때 고른 상품으로 이용권을 만든다
        $ptBooking = $this->createBooking();
        $this->singlePt->update(['is_visible' => 0]);
        $this->singlePt->delete();

        $this->accept($ptBooking)->assertStatus(200);

        $ptTicket = PtTicket::query()->where('pt_product_id', $this->singlePt->id)->sole();
        $this->assertEquals(
            [$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, '1회 PT권', PtProductType::NORMAL, 1, 60, 60000, '2026-05-13', '2027-05-12', null],
            [$ptTicket->center_id, $ptTicket->center_user_id, $ptTicket->trainer_id, $ptTicket->name, $ptTicket->type, $ptTicket->lesson_count, $ptTicket->lesson_minutes, $ptTicket->price, $ptTicket->started_on, $ptTicket->expired_on, $ptTicket->refunded_at]
        );
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'pt_ticket_id' => $ptTicket->id, 'status' => PtBookingStatus::ACCEPTED]);
        $this->assertEquals([$ptTicket->id, 1], [Lesson::query()->where('pt_booking_id', $ptBooking->id)->sole()->pt_ticket_id, Lesson::query()->where('pt_booking_id', $ptBooking->id)->sole()->round]);
        // 담당 트레이너 연결이 PT 이용권 경로로 생긴다. 결제는 만들지 않는다 (대표가 현장 결제를 기록한다)
        $this->assertEquals(TrainerUserSource::TICKET, TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->sole()->source);
        $this->assertEquals(0, Payment::query()->count());

        // 무료 체험 상품이면 무료 체험 이용권이다. 이미 이어진 연결은 그대로 둔다
        $kimMinji = $this->createGangnamCenterUser('김민지');
        TrainerUser::factory()->byCode()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $kimMinji->id]);
        $trialBooking = $this->createBooking(['center_user_id' => $kimMinji->id, 'pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험'], '2026-05-15 08:00:00');

        $this->accept($trialBooking)->assertStatus(200);

        $trialTicket = PtTicket::query()->where('center_user_id', $kimMinji->id)->sole();
        $this->assertEquals([PtProductType::TRIAL, 0, '2026-06-12'], [$trialTicket->type, $trialTicket->price, $trialTicket->expired_on]);
        $this->assertEquals(TrainerUserSource::CODE, TrainerUser::query()->where('center_user_id', $kimMinji->id)->sole()->source);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_신청이_아니면_수락할_수_없다()
    {
        // 다른 트레이너 신청, 지금 센터가 아닌 센터(짐무드 선릉점)의 내 신청
        $otherTrainerBooking = $this->createBooking(['trainer_id' => $this->leeJiwon->id]);
        $seolleungBooking = $this->createBooking(['center_id' => $this->seolleung->id, 'center_user_id' => CenterUser::factory()->create(['center_id' => $this->seolleung->id])->id]);

        foreach ([$otherTrainerBooking, $seolleungBooking] as $ptBooking) {
            $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '내 예약 신청만 처리할 수 있습니다.');
        }

        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수락이_잠금을_기다리는_사이_그_센터에서_퇴사_처리되면_수락되지_않는다()
    {
        $ptBooking = $this->createBooking();
        $this->changeWhenLocked($this->kimMinsu, fn () => CenterTrainer::query()
            ->where('center_id', $this->gangnam->id)
            ->where('trainer_id', $this->kimMinsu->id)
            ->update(['status' => CenterTrainerStatus::RESIGNED]));

        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING]);
        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_탈퇴했거나_명부에서_지운_회원의_신청은_수락하지_못하고_반려한다()
    {
        // 앱에서 탈퇴한 회원, 대표가 회원 목록에서 삭제한 회원
        $withdrawn = $this->createGangnamCenterUser('박지영');
        $withdrawnBooking = $this->createBooking(['center_user_id' => $withdrawn->id]);
        $withdrawn->user->delete();
        $deletedCenterUser = $this->createGangnamCenterUser('김민지');
        $deletedCenterUserBooking = $this->createBooking(['center_user_id' => $deletedCenterUser->id], '2026-05-15 08:00:00');
        $deletedCenterUser->delete();

        foreach ([$withdrawnBooking, $deletedCenterUserBooking] as $ptBooking) {
            $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '탈퇴했거나 헬스장 회원 목록에서 삭제된 회원의 신청은 수락할 수 없습니다.');
            $this->reject($ptBooking)->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::REJECTED);
        }

        // 이용권과 수업이 생기지 않는다
        $this->assertEquals(0, PtTicket::query()->whereIn('center_user_id', [$withdrawn->id, $deletedCenterUser->id])->count());
        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_휴직_중에도_들어온_신청을_수락하고_반려할_수_있다()
    {
        // 휴직 중에는 가능시간을 열지 못하지만 이미 들어온 신청은 처리한다 (정해야할것 07-14)
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::ON_LEAVE]);
        $accepted = $this->createBooking();
        $rejected = $this->createBooking([], '2026-05-15 08:00:00');

        $this->accept($accepted)->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::ACCEPTED);
        $this->reject($rejected)->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::REJECTED);
        $this->assertEquals(1, Lesson::query()->where('pt_booking_id', $accepted->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대기_중이_아닌_신청을_수락할_수_없다()
    {
        foreach ([PtBookingStatus::ACCEPTED, PtBookingStatus::REJECTED, PtBookingStatus::CANCELED] as $status) {
            $ptBooking = $this->createBooking(['status' => $status]);

            $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '이미 응답한 신청입니다.');
        }

        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());
        $this->assertEquals(1, PtTicket::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지난_시각의_신청을_수락할_수_없다()
    {
        $ptBooking = $this->createBooking([], '2026-05-13 09:00:00');

        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE);
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_승인_마감이_지난_신청을_수락할_수_없다()
    {
        // 지금은 수 10:00 이다. 시작 시각이 지금과 같으면 지난 시각이라 응답 대기 목록에서 빠지고 수락하지 않는다 (반려는 된다)
        $ptBooking = $this->createBooking([], '2026-05-13 10:00:00');

        $this->assertEquals([], collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('id')->all());
        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE);
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING]);
        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());

        $this->travelTo(Carbon::parse('2026-05-13 09:29:59'));
        $this->assertEquals([$ptBooking->id], collect($this->getTrainerBookings(0)->assertStatus(200)->json('data'))->pluck('id')->all());
        $this->accept($ptBooking)->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::ACCEPTED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_정각에_시작하는_예약을_취소하거나_바꿀_수_없다()
    {
        $accepted = $this->createAcceptedBooking(['created_at' => '2026-05-13 09:00:00', 'cancel_policy' => PtCancelPolicy::BEFORE_START], '2026-05-13 10:00:00');
        $pending = $this->createBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-13 10:00:00');

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$accepted->id}")->assertStatus(200)->assertJsonPath('data.is_cancelable', 0);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$accepted->id}/cancel")
            ->assertStatus(403)
            ->assertJsonPath('message', '시작 전인 수업만 취소할 수 있습니다.');
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$pending->id}")->assertStatus(200)->assertJsonPath('data.is_reschedulable', 0);
        $this->reschedule($pending, '2026-05-14', '09:00')
            ->assertStatus(403)
            ->assertJsonPath('message', '시작 전인 예약만 바꿀 수 있습니다.');
        $this->assertNotRescheduled($pending);

        // 1초 앞이면 대기 신청은 바꾸고, 승인된 신청은 늦은 취소로 취소한다
        $this->travelTo(Carbon::parse('2026-05-13 09:59:59'));
        $this->reschedule($pending, '2026-05-14', '09:00')->assertStatus(200);
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$accepted->id}/cancel")->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $accepted->lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_같은_시간에_다른_수업이_있으면_수락할_수_없다()
    {
        // 신청 뒤 다른 센터(짐무드 선릉점)에 같은 시간 수업이 잡혔다
        $ptBooking = $this->createBooking();
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id]);
        $this->createLesson($this->createTicket($seolleungCenterUser, $this->kimMinsu), '2026-05-14 07:30:00');

        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '같은 시간에 다른 수업이 있습니다.');

        // 그 수업이 취소되면 수락된다
        Lesson::query()->where('center_user_id', $seolleungCenterUser->id)->update(['status' => LessonStatus::CANCELED]);
        $this->accept($ptBooking)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_남은_횟수가_없는_이용권_신청을_수락할_수_없다()
    {
        $ptTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu, ['lesson_count' => 1]);
        $ptBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $ptTicket->id]);
        // 신청 뒤 대표가 같은 이용권으로 수업을 잡았다
        $this->createLesson($ptTicket, '2026-05-20 08:00:00');

        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '남은 횟수가 없습니다.');
        $this->assertEquals(1, $ptTicket->lessons()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_쓸_수_없게_된_이용권_신청을_수락할_수_없다()
    {
        // 신청 뒤 대표가 환불했다
        $refundedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $refundedBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $refundedTicket->id]);
        $refundedTicket->update(['refunded_at' => '2026-05-13 09:00:00']);

        $this->accept($refundedBooking)->assertStatus(403)->assertJsonPath('message', '환불한 이용권입니다.');

        // 신청 뒤 대표가 만료일을 신청 날짜 앞으로 고쳤다
        $shortenedTicket = $this->createTicket($this->leeJihoon, $this->kimMinsu);
        $shortenedBooking = $this->createBooking(['pt_product_id' => null, 'pt_ticket_id' => $shortenedTicket->id], '2026-05-15 08:00:00');
        $shortenedTicket->update(['expired_on' => '2026-05-14']);

        $this->accept($shortenedBooking)->assertStatus(403)->assertJsonPath('message', '이용권 기간 밖의 날짜입니다.');

        $this->assertEquals(0, Lesson::query()->whereNotNull('pt_booking_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_무료_체험을_받은_회원의_무료_체험_신청을_수락할_수_없다()
    {
        $ptBooking = $this->createBooking(['pt_product_id' => $this->trial->id, 'product_name' => 'PT 무료 체험']);
        // 신청 뒤 다른 트레이너의 무료 체험 이용권이 생겼다 (지운 것도 센다)
        $this->createTicket($this->leeJihoon, $this->leeJiwon, ['type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0])->delete();

        $this->accept($ptBooking)->assertStatus(403)->assertJsonPath('message', '무료 체험은 한 번만 신청할 수 있습니다.');
        $this->assertEquals(0, PtTicket::query()->where('pt_product_id', $this->trial->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_신청을_반려할_수_있다()
    {
        $this->fakeFcm();
        $ptBooking = $this->createBooking();

        $this->reject($ptBooking)
            ->assertStatus(200)
            ->assertJsonPath('data.status', PtBookingStatus::REJECTED)
            ->assertJsonPath('data.responded_at', '2026-05-13 10:00:00');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::REJECTED, 'responded_at' => '2026-05-13 10:00:00']);
        // 그 시각이 다시 열린다
        $this->assertContains('08:00', $this->getThursdaySlots());

        $notification = Notification::query()->where('type', NotificationType::PT_BOOKING_REJECTED)->sole();
        $this->assertEquals(
            [$this->user->getMorphClass(), $this->user->id, '김민수 트레이너', 'PT 예약이 반려됐어요', $ptBooking->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_id]
        );

        // 예약 시각이 지난 대기 신청도 반려한다
        $pastBooking = $this->createBooking([], '2026-05-13 09:00:00');
        $this->reject($pastBooking)->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::REJECTED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대기_중이_아닌_신청을_반려할_수_없다()
    {
        foreach ([PtBookingStatus::ACCEPTED, PtBookingStatus::REJECTED, PtBookingStatus::CANCELED] as $status) {
            $ptBooking = $this->createBooking(['status' => $status, 'responded_at' => null]);

            $this->reject($ptBooking)->assertStatus(403)->assertJsonPath('message', '이미 응답한 신청입니다.');
            $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => $status, 'responded_at' => null]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_신청이_아니면_반려할_수_없다()
    {
        $ptBooking = $this->createBooking(['trainer_id' => $this->leeJiwon->id]);

        $this->reject($ptBooking)->assertStatus(403)->assertJsonPath('message', '내 예약 신청만 처리할 수 있습니다.');
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_예약_API를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->actingAs($this->user)->json('get', '/api/trainer/pt-bookings', ['is_responded' => 0])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예약_신청_목록을_조회할_수_있다()
    {
        $thursday = $this->createBooking(['status' => PtBookingStatus::ACCEPTED, 'created_at' => '2026-05-12 09:00:00']);
        $fridayNight = $this->createBooking(['created_at' => '2026-05-13 09:00:00'], '2026-05-15 23:00:00');
        $leeJiwonBooking = $this->createBooking(['trainer_id' => $this->leeJiwon->id, 'created_at' => '2026-05-11 09:00:00'], '2026-05-18 08:00:00');

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $filters) => collect($this->json('get', '/api/admin/pt-bookings', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 처음 값은 최근에 신청한 것부터
        $this->assertEquals([$fridayNight->id, $thursday->id, $leeJiwonBooking->id], $idsOf([]));
        $this->assertEquals([$leeJiwonBooking->id], $idsOf(['trainer_id' => $this->leeJiwon->id]));
        $this->assertEquals([$thursday->id], $idsOf(['status' => PtBookingStatus::ACCEPTED]));
        $this->assertEquals([], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$fridayNight->id, $thursday->id, $leeJiwonBooking->id], $idsOf(['center_user_id' => $this->leeJihoon->id]));
        // 끝 날짜는 그날 23:59:59 까지다 (예약 시각 기준)
        $this->assertEquals([$fridayNight->id, $thursday->id], $idsOf(['started_at' => '2026-05-14', 'ended_at' => '2026-05-15']));
        $this->assertEquals([$thursday->id, $fridayNight->id, $leeJiwonBooking->id], $idsOf(['order_by' => 'scheduled_started_at', 'order_direction' => 'asc']));

        // 관리자에게는 회원 연락처까지 내려간다
        $this->json('get', '/api/admin/pt-bookings')
            ->assertJsonPath('data.0.trainer.name', '김민수')
            ->assertJsonPath('data.0.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.0.center_user.name', '이*훈')
            ->assertJsonPath('data.0.center_user.contact', StringUtils::maskContact($this->leeJihoon->contact));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_허용하지_않은_값으로_예약_신청_목록을_정렬할_수_없다()
    {
        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/pt-bookings', ['order_by' => 'status'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예약_신청_상세를_조회할_수_있다()
    {
        $ptBooking = $this->createBooking(['purposes' => [PtPurpose::DIET]]);

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/pt-bookings/{$ptBooking->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $ptBooking->id)
            ->assertJsonPath('data.purposes', [PtPurpose::DIET])
            ->assertJsonPath('data.trainer.id', $this->kimMinsu->id)
            ->assertJsonPath('data.center_user.id', $this->leeJihoon->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예약_신청의_운동_목적과_요청_사항을_수정할_수_있다()
    {
        $ptBooking = $this->createBooking();

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/pt-bookings/{$ptBooking->id}", [
            'purposes' => [PtPurpose::REHAB, PtPurpose::BULK_UP],
            'description' => '허리 재활 위주로 부탁드립니다.',
            'status' => PtBookingStatus::ACCEPTED,
            'scheduled_started_at' => '2026-05-20 08:00:00',
            'pt_ticket_id' => $this->summerTicket->id,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.purposes', [PtPurpose::REHAB, PtPurpose::BULK_UP])
            ->assertJsonPath('data.description', '허리 재활 위주로 부탁드립니다.');

        // 상태, 시각, 이용권은 바뀌지 않는다
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING, 'scheduled_started_at' => '2026-05-14 08:00:00', 'pt_ticket_id' => null]);

        $this->json('patch', "/api/admin/pt-bookings/{$ptBooking->id}", ['purposes' => ['YOGA']])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_예약_신청을_삭제할_수_있다()
    {
        $pending = $this->createBooking();
        $rejected = $this->createBooking(['status' => PtBookingStatus::REJECTED]);
        $other = $this->createBooking([], '2026-05-15 08:00:00');

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-bookings', ['ids' => [$pending->id, $rejected->id]])->assertStatus(200);

        $this->assertDatabaseMissing('pt_bookings', ['id' => $pending->id]);
        $this->assertDatabaseMissing('pt_bookings', ['id' => $rejected->id]);
        $this->assertDatabaseHas('pt_bookings', ['id' => $other->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_수업이_생긴_신청을_삭제할_수_없다()
    {
        $pending = $this->createBooking();
        $accepted = $this->createBooking(['status' => PtBookingStatus::ACCEPTED], '2026-05-15 08:00:00');

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-bookings', ['ids' => [$pending->id, $accepted->id]])
            ->assertStatus(403)
            ->assertJsonPath('message', '수업이 생긴 신청은 지울 수 없습니다.');

        $this->assertDatabaseHas('pt_bookings', ['id' => $pending->id]);
        $this->assertDatabaseHas('pt_bookings', ['id' => $accepted->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_승인_뒤_취소한_신청을_삭제할_수_없다()
    {
        /*
         * 승인 뒤 회원이 취소한 신청은 CANCELED 지만 그 신청으로 생긴 수업이 신청을 가리킨다. 상태와 상관없이 수업이 있는 신청은 지우지 않는다.
         * MySQL 에서는 지우면 lessons.pt_booking_id 외래 키로 500 이 난다. SQLite 테스트 DB 는 나중에 건 외래 키가 없어 여기서는 막는 응답과 행이 남는지만 본다
         */
        $canceledAfterAccepted = $this->createAcceptedBooking([], '2026-05-15 08:00:00');
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$canceledAfterAccepted->id}/cancel")->assertStatus(200);
        $pending = $this->createBooking();

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-bookings', ['ids' => [$pending->id, $canceledAfterAccepted->id]])
            ->assertStatus(403)
            ->assertJsonPath('message', '수업이 생긴 신청은 지울 수 없습니다.');

        $this->assertDatabaseHas('pt_bookings', ['id' => $pending->id]);
        $this->assertDatabaseHas('pt_bookings', ['id' => $canceledAfterAccepted->id, 'status' => PtBookingStatus::CANCELED]);
        $this->assertDatabaseHas('lessons', ['pt_booking_id' => $canceledAfterAccepted->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_예약_신청과_가능시간을_바꿀_수_없다()
    {
        // 공용 수정은 모델과 컬럼을 가리지 않아 막지 않으면 서버가 정하는 상태, 시각, 첫 날짜를 고칠 수 있다
        $ptBooking = $this->createBooking();
        $availability = Availability::query()->where('day', Weekday::THU)->firstOrFail();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/pt-bookings/{$ptBooking->id}", 'status' => PtBookingStatus::ACCEPTED, 'scheduled_started_at' => '2026-05-13 08:00:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '예약 신청은 예약 신청 수정에서 바꿔 주세요.');
        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/availabilities/{$availability->id}", 'started_on' => '2026-05-12', 'end_time' => '24:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '가능시간은 수정할 수 없습니다.');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'status' => PtBookingStatus::PENDING, 'scheduled_started_at' => '2026-05-14 08:00:00']);
        $this->assertDatabaseHas('availabilities', ['id' => $availability->id, 'started_on' => $availability->started_on, 'end_time' => '12:00']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자_예약_API를_쓸_수_없다()
    {
        $this->actingAs($this->user)->json('get', '/api/admin/pt-bookings')->assertStatus(401);
        $this->actingAs($this->kimMinsu)->json('get', '/api/admin/pt-bookings')->assertStatus(401);
    }
    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_마감이_지난_대기_신청은_자동으로_끝낸다()
    {
        $closing = $this->createBooking([], '2026-05-13 10:30:00');
        $open = $this->createBooking([], '2026-05-13 10:31:00');
        $passed = $this->createBooking([], '2026-05-13 09:00:00');
        $old = $this->createBooking([], '2026-05-10 09:00:00');
        $accepted = $this->createAcceptedBooking([], '2026-05-13 10:20:00');

        $this->accept($closing)->assertStatus(403)->assertJsonPath('message', PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE);

        $this->artisan('pt-bookings:close-unapproved')->assertSuccessful();
        $this->artisan('pt-bookings:close-unapproved')->assertSuccessful();

        $this->assertSame(PtBookingStatus::REJECTED, $closing->fresh()->status);
        $this->assertNotNull($closing->fresh()->expired_at);
        $this->assertSame(PtBookingStatus::PENDING, $open->fresh()->status);
        $this->assertSame(PtBookingStatus::REJECTED, $passed->fresh()->status);
        $this->assertSame(PtBookingStatus::PENDING, $old->fresh()->status);
        $this->assertSame(PtBookingStatus::ACCEPTED, $accepted->fresh()->status);
        $this->assertSame(2, Notification::query()->where('type', NotificationType::PT_BOOKING_REJECTED)->count());
        $this->assertSame(2, Notification::query()->where('type', NotificationType::PT_BOOKING_CANCELED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 시작_30분_안의_시간은_회원이_고를_수_없다()
    {
        $this->assertTrue(PtBooking::isApprovalDeadlinePassed('2026-05-13 10:30:00'));
        $this->assertFalse(PtBooking::isApprovalDeadlinePassed('2026-05-13 10:31:00'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_없는_신청은_신청_뒤_상품을_고쳐도_신청_때_값으로_이용권을_만든다()
    {
        $this->storeBooking(['pt_product_id' => $this->trial->id])->assertStatus(200);
        $this->trial->update(['name' => '바뀐 체험', 'lesson_count' => 5, 'price' => 1000, 'valid_months' => 12]);

        $this->accept(PtBooking::query()->latest('id')->first())->assertStatus(200);

        $ptTicket = PtTicket::query()->latest('id')->first();
        $this->assertSame(['PT 무료 체험', 1, 0, '2026-06-12'], [$ptTicket->name, (int) $ptTicket->lesson_count, (int) $ptTicket->price, $ptTicket->expired_on]);
    }
}
