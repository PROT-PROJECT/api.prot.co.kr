<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Enums\InquiryType;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\SatisfactionKeyword;
use App\Enums\SubscriptionStatus;
use App\Enums\Weekday;
use App\Http\Middleware\OwnerMiddleware;
use App\Http\Middleware\UsableCenterMiddleware;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Message;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Services\SubscriptionBilling;
use Carbon\Carbon;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;
use Tests\Concerns\CreatesTrainers;

/*
 * 이용요금을 결제하지 않아 이용할 수 없는 센터를 막는다 (고객 답 12-14, 설계서 17 이용요금.md).
 * 회원과 트레이너는 그 센터로 일하지 못하고 예약 알림도 받지 않지만 지난 기록은 보고 예약은 취소한다. 대표는 요금 결제에 필요한 API 만 쓴다.
 * 2027년 1월 5일(화) 15시가 지금이고, 이지훈과 김민수의 지금 센터는 12월 20일에 첫 결제를 한 강남점이다
 */
class UnusableCentersTest extends BaseTestCase
{
    use CreatesSubscriptions, CreatesTrainers;

    private CenterSubscription $subscription;

    private Center $gangnam;

    private Center $yeoksam;

    private CenterUser $leeJihoon;

    private Trainer $kimMinsu;

    private PtTicket $ptTicket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2027-01-05 15:00:00');

        $this->subscription = $this->createActiveSubscription('2026-12-20');
        $this->gangnam = $this->subscription->center;
        // 결제 없이 이용하는 다른 대표의 센터
        $this->yeoksam = Center::factory()->create(['name' => '짐무드 역삼점']);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id]);
        $this->ptTicket = PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'lesson_count' => 10]);
    }

    // 강남점의 이용이 끝났다
    private function endGangnam(): void
    {
        $this->subscription->update(['status' => SubscriptionStatus::ENDED, 'next_charge_on' => null, 'ended_at' => now()->format('Y-m-d H:i:s')]);
        // 모델이 들고 있던 예전 값으로 요청하지 않게 계정을 다시 읽는다
        $this->user = User::query()->findOrFail($this->user->id);
        $this->kimMinsu = Trainer::query()->findOrFail($this->kimMinsu->id);
    }

    private function linkToYeoksam(): CenterUser
    {
        return CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
    }

    private function createLesson(array $attributes = []): Lesson
    {
        return Lesson::factory()->create(['pt_ticket_id' => $this->ptTicket->id, ...$attributes]);
    }

    private function countNotifications(string $type): int
    {
        return Notification::query()->where('type', $type)->count();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용이_끝난_센터로_일할_수_없고_다시_결제하면_그_센터로_돌아온다()
    {
        $this->actingAs($this->user)->json('get', '/api/users/me')->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.unavailable_center', null);

        $this->endGangnam();

        // 화면이 강남점을 보내도 같다
        foreach ([[], [Center::REQUEST_HEADER => (string) $this->gangnam->id]] as $headers) {
            $this->actingAs($this->user)->json('get', '/api/users/me', [], $headers)->assertStatus(200)
                ->assertJsonPath('data.center_id', null)
                ->assertJsonPath('data.center', null)
                ->assertJsonPath('data.unavailable_center', ['id' => $this->gangnam->id, 'name' => '스트롱핏 강남점']);
            $this->json('get', '/api/check-ins', [], $headers)->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
            $this->json('get', '/api/mypage', [], $headers)->assertStatus(403);
        }

        $this->json('post', '/api/check-ins', ['check_in_code' => $this->gangnam->check_in_code])->assertStatus(403);
        $this->assertSame(0, $this->leeJihoon->checkIns()->count());
        // 저장된 지금 센터는 그대로 둔다
        $this->assertSame($this->gangnam->id, $this->user->fresh()->center_id);

        $this->subscription->update(['status' => SubscriptionStatus::ACTIVE]);

        $this->json('get', '/api/users/me')->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.unavailable_center', null);
        $this->json('get', '/api/check-ins')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이용이_끝난_센터로_일할_수_없고_다시_결제하면_그_센터로_돌아온다()
    {
        $lesson = $this->createLesson();
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->endGangnam();

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/trainers/me')->assertStatus(200)
            ->assertJsonPath('data.center_id', null)
            ->assertJsonPath('data.center', null)
            ->assertJsonPath('data.unavailable_center', ['id' => $this->gangnam->id, 'name' => '스트롱핏 강남점']);

        $this->json('get', '/api/trainer/users')->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        $this->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(403);
        $this->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        // 홈은 지금 센터가 없는 트레이너처럼 빈 값이고, 내 프로필의 소속 센터에도 지금 센터가 없다
        $this->json('get', '/api/trainer/home')->assertStatus(200)->assertJsonPath('data.next_lesson', null);
        $this->json('get', '/api/trainer/profile')->assertStatus(200)->assertJsonPath('data.centers.0.is_current', 0);

        $this->assertSame(PtBookingStatus::PENDING, $ptBooking->fresh()->status);
        $this->assertSame($this->gangnam->id, $this->kimMinsu->fresh()->center_id);

        $this->subscription->update(['status' => SubscriptionStatus::ACTIVE]);

        $this->json('get', '/api/trainer/trainers/me')->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.unavailable_center', null);
        $this->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200);
        $this->json('get', '/api/trainer/profile')->assertStatus(200)->assertJsonPath('data.centers.0.is_current', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터를_보낸_화면은_저장된_다른_센터로_옮겨_간다()
    {
        $this->linkToYeoksam();
        $this->user->update(['center_id' => $this->yeoksam->id]);
        $this->endGangnam();

        $this->actingAs($this->user)->json('get', '/api/users/me', [], [Center::REQUEST_HEADER => (string) $this->gangnam->id])->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.center.name', '짐무드 역삼점')
            ->assertJsonPath('data.unavailable_center', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인_응답에도_이용이_끝난_센터가_구분된다()
    {
        $this->user->update(['contact' => '01012345678']);
        $this->endGangnam();
        $this->logout();
        $this->verifyContact('01012345678');

        $this->json('post', '/api/sign-in', ['contact' => '01012345678'])->assertStatus(200)
            ->assertJsonPath('data.user.center_id', null)
            ->assertJsonPath('data.user.unavailable_center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자와_대표가_보는_계정의_지금_센터는_그대로다()
    {
        $this->endGangnam();

        $this->actingAs($this->admin)->json('get', "/api/admin/users/{$this->user->id}")->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonMissingPath('data.unavailable_center');

        $this->actingAs($this->gangnam->owner)->json('get', '/api/owner/owners/me')->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonMissingPath('data.unavailable_center');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용할_수_없는_센터는_센터_목록과_문의할_헬스장_목록에_없다()
    {
        $this->linkToYeoksam();
        $getNames = fn (string $uri) => collect($this->actingAs($this->user)->json('get', $uri)->assertStatus(200)->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['스트롱핏 강남점', '짐무드 역삼점'], $getNames('/api/centers'));
        $this->assertSame(['스트롱핏 강남점', '짐무드 역삼점'], $getNames('/api/inquiries/centers'));

        $this->endGangnam();

        $this->assertSame(['짐무드 역삼점'], $getNames('/api/centers'));
        $this->assertSame(['짐무드 역삼점'], $getNames('/api/inquiries/centers'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용할_수_없는_센터를_고르거나_문의할_수_없다()
    {
        $this->endGangnam();

        // 이미 이어진 회원도, 처음 고르는 회원도 고를 수 없다
        foreach ([$this->user, $this->other] as $user) {
            $this->actingAs($user)->json('post', '/api/center-users', ['center_id' => $this->gangnam->id, 'agrees' => ['third_party' => true]])
                ->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);
        }

        $this->assertNull($this->other->fresh()->center_id);
        $this->assertSame(1, $this->gangnam->centerUsers()->count());

        $this->actingAs($this->user)->json('post', '/api/inquiries', [
            'center_id' => $this->gangnam->id,
            'type' => InquiryType::FACILITY,
            'title' => '러닝머신 5번 소음이 심해요',
            'description' => '점검 부탁드립니다.',
        ])->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);
        $this->assertSame(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이용할_수_없는_센터를_더하거나_고를_수_없고_소속_목록에서_구분한다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE]);
        $this->endGangnam();

        $this->actingAs($parkJungho)->json('post', '/api/trainer/center-trainers', ['agrees' => ['third_party' => true], 'code' => $this->gangnam->code])
            ->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);
        $this->assertSame(1, $parkJungho->centerTrainers()->count());

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/centers/{$this->gangnam->id}/select")
            ->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);

        $this->json('post', '/api/trainer/center-trainers', ['agrees' => ['third_party' => true], 'code' => $this->yeoksam->code])->assertStatus(200);
        $usableByName = collect($this->json('get', '/api/trainer/center-trainers')->assertStatus(200)->json('data'))->pluck('center.is_usable', 'center.name')->all();
        $this->assertEquals(['스트롱핏 강남점' => 0, '짐무드 역삼점' => 1], $usableByName);
        // 이용 가능한 센터를 더하면 그 센터가 지금 센터가 된다
        $this->assertSame($this->yeoksam->id, $this->kimMinsu->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터에서_진행하던_수업은_다른_센터의_수업_시작을_막지_않는다()
    {
        $this->createLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => now()->subMinutes(30)->format('Y-m-d H:i:s'), 'scheduled_started_at' => '2027-01-05 14:30:00', 'scheduled_ended_at' => '2027-01-05 15:30:00']);

        $yeoksamUser = $this->linkToYeoksam();
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/center-trainers', ['agrees' => ['third_party' => true], 'code' => $this->yeoksam->code])->assertStatus(200);
        $this->kimMinsu->fresh()->update(['center_id' => $this->yeoksam->id]);
        $yeoksamTicket = PtTicket::factory()->create(['center_user_id' => $yeoksamUser->id, 'trainer_id' => $this->kimMinsu->id, 'lesson_count' => 10]);
        $yeoksamLesson = Lesson::factory()->create(['pt_ticket_id' => $yeoksamTicket->id, 'scheduled_started_at' => '2027-01-05 15:00:00', 'scheduled_ended_at' => '2027-01-05 16:00:00']);
        $routine = Routine::factory()->create(['center_user_id' => $yeoksamUser->id, 'trainer_id' => $this->kimMinsu->id]);
        RoutineExercise::factory()->create(['routine_id' => $routine->id]);

        $start = fn () => $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$yeoksamLesson->id}/start", ['routine_id' => $routine->id]);

        $this->kimMinsu = $this->kimMinsu->fresh();
        $start()->assertStatus(403)->assertJsonPath('message', '스트롱핏 강남점에서 진행 중인 수업을 먼저 종료해주세요.');

        $this->endGangnam();

        $start()->assertStatus(200)->assertJsonPath('data.status', LessonStatus::IN_PROGRESS);
    }

    // 트레이너가 이용이 끝난 센터의 수업을 끝낼 수 없어, 막으면 그 센터를 근무 센터에서 영영 지우지 못한다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터는_예정된_수업이_남아_있어도_근무_센터에서_삭제한다()
    {
        $this->createLesson(['scheduled_started_at' => '2027-01-07 10:00:00', 'scheduled_ended_at' => '2027-01-07 11:00:00']);
        $centerTrainer = $this->kimMinsu->centerTrainers()->sole();
        $delete = fn () => $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/center-trainers/{$centerTrainer->id}");
        $delete()->assertStatus(403)->assertJsonPath('message', '예정된 수업이 있는 헬스장은 삭제할 수 없습니다.');

        $this->endGangnam();

        $delete()->assertStatus(200);
        $this->assertSame([0, null], [$this->kimMinsu->centerTrainers()->count(), $this->kimMinsu->fresh()->center_id]);
    }

    // PROT 이용이 끝나도 헬스장에서는 예정대로 수업할 수 있다. 같은 시간에 다른 센터의 예약을 받지 않고, 수업하지 않게 되면 회원이 예약을 취소한다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터의_예정된_수업은_취소하기_전까지_다른_센터의_예약_시간을_막는다()
    {
        $ptBooking = PtBooking::factory()->accepted()->create([
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_ticket_id' => $this->ptTicket->id,
            'scheduled_started_at' => '2027-01-07 10:00:00',
            'scheduled_ended_at' => '2027-01-07 11:00:00',
        ]);
        $this->createLesson(['pt_booking_id' => $ptBooking->id, 'scheduled_started_at' => '2027-01-07 10:00:00', 'scheduled_ended_at' => '2027-01-07 11:00:00']);
        CenterTrainer::factory()->create(['center_id' => $this->yeoksam->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->createWeeklyAvailability($this->kimMinsu, $this->yeoksam, Weekday::THU, '10:00', '12:00');
        $this->endGangnam();

        $getSlots = fn () => Availability::getFreeSlots($this->kimMinsu, $this->yeoksam, Carbon::parse('2027-01-07'), 60);
        $this->assertSame(['11:00'], $getSlots());

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);
        $this->assertSame(['10:00', '11:00'], $getSlots());
    }

    // 지금 센터의 이용이 끝날 때는 옮겨 갈 센터가 없었다. 나중에 열린 소속 센터로 옮기지 않으면 홈에 근무 센터가 없다고 나오고 고를 수도 없다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용할_수_없는_센터에_머물던_트레이너는_다른_소속_센터가_열리면_그_센터로_옮긴다()
    {
        $openings = [
            '결제' => fn (CenterSubscription $subscription) => app(SubscriptionBilling::class)->chargeNow($subscription->id, ['amount' => 174900, 'billing_day' => 5]),
            '결제 없이 이용' => fn (CenterSubscription $subscription) => app(SubscriptionBilling::class)->updateTerms($subscription, ['is_exempt' => 1]),
        ];
        $this->endGangnam();

        foreach ($openings as $name => $open) {
            $subscription = $this->createSubscription(['billing_key' => 'billing-key-2'], ['name' => '스트롱핏 잠실점']);
            $waitingTrainer = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $subscription->center_id => CenterTrainerStatus::ACTIVE]);
            $workingTrainer = $this->createTrainer('장인범', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE, $subscription->center_id => CenterTrainerStatus::ACTIVE]);
            $resignedTrainer = $this->createTrainer('한지우', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $subscription->center_id => CenterTrainerStatus::RESIGNED]);

            $open($subscription);

            $this->assertTrue($subscription->center->fresh()->isUsable(), $name);
            $this->assertSame(
                [$subscription->center_id, $this->yeoksam->id, $this->gangnam->id],
                [$waitingTrainer->fresh()->center_id, $workingTrainer->fresh()->center_id, $resignedTrainer->fresh()->center_id],
                $name,
            );
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너는_이용이_끝난_센터의_대화를_볼_수만_있다()
    {
        $conversation = Conversation::factory()->create(['center_id' => $this->gangnam->id, 'type' => ConversationType::USER_TRAINER, 'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        Message::factory()->create(['conversation_id' => $conversation->id]);
        $this->endGangnam();

        foreach ([[$this->user, '/api'], [$this->kimMinsu, '/api/trainer']] as [$account, $path]) {
            $this->actingAs($account)->json('get', "{$path}/conversations/{$conversation->id}")->assertStatus(200);
            $this->json('get', "{$path}/conversations/{$conversation->id}/messages")->assertStatus(200)->assertJsonCount(1, 'data');
            $this->json('post', "{$path}/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => '내일 수업 있나요?'])
                ->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);
        }

        $this->assertSame(1, $conversation->messages()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용이_끝난_센터의_예약을_바꿀_수_없고_보거나_취소할_수_있다()
    {
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")->assertStatus(200)->assertJsonPath('data.is_reschedulable', 1);

        $this->endGangnam();

        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")->assertStatus(200)
            ->assertJsonPath('data.is_reschedulable', 0)
            ->assertJsonPath('data.is_cancelable', 1);
        $this->json('get', "/api/pt-bookings/{$ptBooking->id}/slots", ['date' => '2027-01-07'])->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);
        $this->json('patch', "/api/pt-bookings/{$ptBooking->id}/reschedule", ['date' => '2027-01-07', 'start_time' => '10:00'])
            ->assertStatus(403)->assertJsonPath('message', Center::UNUSABLE_MESSAGE);

        $this->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);
        $this->assertSame(PtBookingStatus::CANCELED, $ptBooking->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제창을_띄운_사이_이용이_끝난_센터의_PT_예약은_승인하지_않는다()
    {
        $ptProduct = PtProduct::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id, 'price' => 60000, 'lesson_minutes' => 60]);
        $order = PtBookingOrder::query()->create([
            'order_id' => PtBookingOrder::generateOrderId(),
            'order_name' => $ptProduct->name,
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $ptProduct->id,
            'lesson_count' => 1,
            'lesson_minutes' => 60,
            'valid_months' => 1,
            'amount' => 60000,
            'date' => '2027-01-07',
            'start_time' => '10:00',
        ]);
        $this->endGangnam();

        // 토스페이먼츠에 승인을 요청하지 않아 돈이 빠져나가지 않는다
        $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders/confirm', ['payment_key' => 'tgen_1', 'order_id' => $order->order_id, 'amount' => 60000])
            ->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        Http::assertNothingSent();
        $this->assertNull($order->fresh()->toss_payment_key);
        $this->assertSame(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용이_끝난_센터의_수업일지와_문의를_보고_만족도와_후기를_남긴다()
    {
        $lesson = $this->createLesson(['status' => LessonStatus::COMPLETED, 'scheduled_started_at' => '2027-01-04 10:00:00', 'scheduled_ended_at' => '2027-01-04 11:00:00', 'started_at' => '2027-01-04 10:00:00', 'ended_at' => '2027-01-04 11:00:00']);
        LessonJournal::factory()->written()->create(['lesson_id' => $lesson->id]);
        Inquiry::factory()->create(['center_user_id' => $this->leeJihoon->id]);
        $this->endGangnam();

        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(200);
        $this->json('get', '/api/inquiries')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->json('patch', "/api/lessons/{$lesson->id}/satisfaction", ['satisfaction' => LessonSatisfaction::LIKE])->assertStatus(200);
        $this->json('patch', "/api/lessons/{$lesson->id}/satisfaction", [
            'satisfaction' => LessonSatisfaction::LIKE,
            'keywords' => [SatisfactionKeyword::POSTURE_CARE],
            'review' => '자세를 꼼꼼하게 봐주셨어요.',
        ])->assertStatus(200);

        $this->assertSame(1, Review::query()->count());
        $this->assertSame([SatisfactionKeyword::POSTURE_CARE], $lesson->getKeywordValues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용할_수_없는_센터의_수업과_루틴과_공지_알림은_보내지_않는다()
    {
        $this->createLesson(['scheduled_started_at' => '2027-01-05 15:20:00', 'scheduled_ended_at' => '2027-01-05 16:20:00', 'created_at' => '2027-01-04 10:00:00']);
        $this->createLesson(['status' => LessonStatus::COMPLETED, 'scheduled_started_at' => '2027-01-04 09:00:00', 'scheduled_ended_at' => '2027-01-04 10:00:00', 'started_at' => '2027-01-04 09:00:00', 'ended_at' => '2027-01-04 10:00:00']);
        Routine::factory()->create([
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'repeat_weekdays' => [Weekday::TUE],
            'is_start_alarm_on' => 1,
            'start_alarm_time' => '15:00',
            'updated_at' => '2027-01-04 10:00:00',
        ]);
        Notice::factory()->scheduledAt(now()->subMinute())->create(['center_id' => $this->gangnam->id, 'is_push' => 1]);

        $sendAll = function () {
            foreach (['notifications:lesson-reminders', 'notifications:routine-reminders', 'notices:push'] as $command) {
                $this->artisan($command)->assertSuccessful();
            }
        };

        $this->endGangnam();
        $sendAll();
        $this->assertSame(0, Notification::query()->count());

        // 이용할 수 있는 센터면 모두 보낸다 (위 준비가 알림을 만드는 조건을 갖췄는지 확인한다)
        $this->subscription->update(['status' => SubscriptionStatus::ACTIVE]);
        $sendAll();
        $this->assertSame(
            [2, 1, 1, 1],
            array_map(fn (string $type) => $this->countNotifications($type), [NotificationType::LESSON_REMINDER, NotificationType::JOURNAL_MISSING, NotificationType::ROUTINE_REMINDER, NotificationType::NOTICE_PUBLISHED]),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_멈춘_동안_게시된_공지는_다시_결제해도_보내지_않고_그_뒤에_게시되는_공지만_보낸다()
    {
        Notice::factory()->scheduledAt(Carbon::parse('2027-01-06 09:00:00'))->create(['center_id' => $this->gangnam->id, 'is_push' => 1, 'title' => '멈춘 동안의 공지']);
        Notice::factory()->scheduledAt(Carbon::parse('2027-01-08 18:00:00'))->create(['center_id' => $this->gangnam->id, 'is_push' => 1, 'title' => '다시 결제한 뒤의 공지']);
        $this->endGangnam();

        Carbon::setTestNow('2027-01-08 15:00:00');
        $this->subscription->update(['billing_key' => 'billing-key-2']);
        app(SubscriptionBilling::class)->chargeNow($this->subscription->id, ['amount' => 174900, 'billing_day' => 8]);
        $this->assertTrue($this->gangnam->fresh()->isUsable());

        $this->artisan('notices:push')->assertSuccessful();
        $this->assertSame(0, $this->countNotifications(NotificationType::NOTICE_PUBLISHED));

        Carbon::setTestNow('2027-01-08 18:00:00');
        $this->artisan('notices:push')->assertSuccessful();
        // 이지훈만 받는다 (전체 회원 공지)
        $this->assertSame(['다시 결제한 뒤의 공지'], Notification::query()->where('type', NotificationType::NOTICE_PUBLISHED)->pluck('title')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_중인_센터의_정기결제는_아직_보내지_않은_공지를_건드리지_않는다()
    {
        // 밤에 게시돼 아침에 보내려고 남긴 이벤트
        $event = Notice::factory()->event()->scheduledAt(Carbon::parse('2027-01-19 22:00:00'))->create(['center_id' => $this->gangnam->id, 'is_push' => 1]);

        $this->runChargesOn('2027-01-20');

        $this->assertSame(1, $this->countTossCharges());
        $this->assertNull($event->fresh()->pushed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이용할_수_없는_지점에서_요금_결제에_필요한_API_만_쓴다()
    {
        $owner = $this->gangnam->owner;
        $seocho = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 서초점']);
        $this->actingAs($owner)->json('get', '/api/owner/dashboard')->assertStatus(200);

        $this->endGangnam();

        foreach (['/api/owner/owners/me', '/api/owner/centers', '/api/owner/center', '/api/owner/subscription', '/api/owner/subscription/payments'] as $uri) {
            $this->actingAs($owner)->json('get', $uri)->assertStatus(200);
        }

        $this->json('get', '/api/owner/center')->assertJsonPath('data.is_usable', 0)->assertJsonPath('data.subscription.status', SubscriptionStatus::ENDED);

        foreach (['/api/owner/dashboard', '/api/owner/center-users', '/api/owner/notices', '/api/owner/payments'] as $uri) {
            $this->json('get', $uri)->assertStatus(403)->assertJsonPath('message', UsableCenterMiddleware::PAYMENT_REQUIRED_MESSAGE);
        }

        $this->json('patch', '/api/owner/center', ['name' => '이름 변경'])->assertStatus(403)->assertJsonPath('message', UsableCenterMiddleware::PAYMENT_REQUIRED_MESSAGE);
        $this->assertSame('스트롱핏 강남점', $this->gangnam->fresh()->name);

        // 이용할 수 있는 다른 지점은 그대로 쓴다
        $this->json('get', '/api/owner/dashboard', [], [Center::REQUEST_HEADER => (string) $seocho->id])->assertStatus(200);
        $this->json('patch', "/api/owner/centers/{$seocho->id}/select")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_API_는_열어둔_것을_빼고_모두_이용할_수_있는_지점에서만_쓴다()
    {
        $openUris = collect(Route::getRoutes()->getRoutes())
            ->filter(function (RoutingRoute $route) {
                $middleware = app('router')->gatherRouteMiddleware($route);

                return in_array(OwnerMiddleware::class, $middleware, true) && !in_array(UsableCenterMiddleware::class, $middleware, true);
            })
            ->map(fn (RoutingRoute $route) => "{$route->methods()[0]} {$route->uri()}")
            ->sort()->values()->all();

        $this->assertSame([
            'DELETE api/owner/subscription/cancel',
            'GET api/owner/center',
            'GET api/owner/centers',
            'GET api/owner/hq-notices',
            'GET api/owner/notifications',
            'GET api/owner/notifications/summary',
            'GET api/owner/owners/me',
            'GET api/owner/subscription',
            'GET api/owner/subscription/contract',
            'GET api/owner/subscription/payments',
            'PATCH api/owner/centers/{center}/select',
            'PATCH api/owner/notifications/read-all',
            'PATCH api/owner/notifications/{notification}/read',
            'POST api/owner/broadcasting/auth',
            'POST api/owner/centers',
            'POST api/owner/logout',
            'POST api/owner/subscription/cancel',
            'POST api/owner/subscription/card',
            'POST api/owner/subscription/contract/agreement',
            'POST api/owner/subscription/pay',
        ], $openUris);
    }
}
