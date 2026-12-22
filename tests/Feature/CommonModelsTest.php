<?php

namespace Tests\Feature;

use App\Enums\CenterHourType;
use App\Enums\CenterTrainerStatus;
use App\Enums\WithdrawReason;
use App\Http\Resources\PtTicketResource;
use App\Http\Resources\UserResource;
use App\Models\Center;
use App\Models\CenterHour;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\MembershipProduct;
use App\Models\Payment;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\StringUtils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

/*
 * 공통 모델(00 구조.md)의 계산과 규칙. API 는 각 묶음이 만들어 여기서는 모델 함수로 확인한다
 */
class CommonModelsTest extends BaseTestCase
{
    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centerUser = CenterUser::factory()->create();
    }

    protected function tearDown(): void
    {
        StringUtils::createCodesUsing(null);

        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 살아_있는_회원권은_환불하지_않았고_오늘이_기간_안이다()
    {
        $startsToday = Membership::factory()->for($this->centerUser)->create(['started_on' => today()->toDateString(), 'ended_on' => today()->addMonth()->toDateString()]);
        $endsToday = Membership::factory()->for($this->centerUser)->create(['started_on' => today()->subMonth()->toDateString(), 'ended_on' => today()->toDateString()]);
        Membership::factory()->for($this->centerUser)->expired()->create();
        Membership::factory()->for($this->centerUser)->notStarted()->create();
        Membership::factory()->for($this->centerUser)->refunded()->create();

        $aliveIds = Membership::query()->alive()->orderBy('id')->pluck('id')->all();

        $this->assertEquals([$startsToday->id, $endsToday->id], $aliveIds);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 살아_있는_PT_이용권은_남은_횟수가_1_이상이어야_한다()
    {
        $remaining = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 2]);
        Lesson::factory()->for($remaining)->completed()->create();
        // 취소한 수업은 횟수를 쓰지 않는다
        Lesson::factory()->for($remaining)->canceled()->create();

        // 예정 수업도 횟수를 쓴다 (완료 1 + 예정 1 = 2회)
        $exhausted = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 2]);
        Lesson::factory()->for($exhausted)->completed()->create();
        Lesson::factory()->for($exhausted)->create();

        PtTicket::factory()->for($this->centerUser)->expired()->create();
        PtTicket::factory()->for($this->centerUser)->notStarted()->create();
        PtTicket::factory()->for($this->centerUser)->refunded()->create();
        $expiresToday = PtTicket::factory()->for($this->centerUser)->create(['started_on' => today()->subMonth()->toDateString(), 'expired_on' => today()->toDateString()]);

        $aliveIds = PtTicket::query()->alive()->orderBy('id')->pluck('id')->all();

        $this->assertEquals([$remaining->id, $expiresToday->id], $aliveIds);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_이용권의_진행_횟수는_취소되지_않은_수업_수다()
    {
        $ticket = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 30]);
        Lesson::factory()->for($ticket)->completed()->count(10)->create();
        Lesson::factory()->for($ticket)->inProgress()->create();
        Lesson::factory()->for($ticket)->count(1)->create();
        Lesson::factory()->for($ticket)->canceled()->count(3)->create();

        $this->assertEquals(12, $ticket->getUsedCount());
        $this->assertEquals(18, $ticket->getRemainingCount());

        // 목록에서 같이 읽은 값도 같다
        $loaded = PtTicket::query()->withUsedCount()->find($ticket->id);
        $this->assertEquals(12, $loaded->getUsedCount());
        $this->assertEquals(18, $loaded->getRemainingCount());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_이용권의_진행_횟수는_늦게_취소한_수업을_센다()
    {
        // 수업 시작 24시간 안에 취소한 수업은 쓴 것으로 세고, 제때 취소한 수업은 돌려준다 (07 승인 뒤 취소, 정해야할것 07-17)
        $ticket = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 10]);
        Lesson::factory()->for($ticket)->completed()->count(2)->create();
        Lesson::factory()->for($ticket)->lateCanceled()->count(3)->create();
        Lesson::factory()->for($ticket)->canceled()->count(4)->create();

        $this->assertEquals([5, 5], [$ticket->getUsedCount(), $ticket->getRemainingCount()]);

        $loaded = PtTicket::query()->withUsedCount()->find($ticket->id);
        $this->assertEquals([5, 5], [$loaded->getUsedCount(), $loaded->getRemainingCount()]);

        // 1회권을 늦게 취소하면 남은 횟수가 없어 끝난 이용권이다. 제때 취소한 1회권은 살아 있다
        $lateTicket = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 1]);
        Lesson::factory()->for($lateTicket)->lateCanceled()->create();
        $timelyTicket = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 1]);
        Lesson::factory()->for($timelyTicket)->canceled()->create();

        $this->assertEquals([$ticket->id, $timelyTicket->id], PtTicket::query()->alive()->orderBy('id')->pluck('id')->all());
        $this->assertEquals([$lateTicket->id], PtTicket::query()->ended()->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_이용권_응답은_진행_횟수를_한_번만_센다()
    {
        $ticket = PtTicket::factory()->for($this->centerUser)->create();
        Lesson::factory()->for($ticket)->completed()->count(2)->create();
        $request = Request::create('/api/pt-tickets/current');

        DB::enableQueryLog();
        $data = PtTicketResource::make(PtTicket::find($ticket->id))->toArray($request);
        $lessonQueries = collect(DB::getQueryLog())->filter(fn ($query) => Str::contains($query['query'], '"lessons"'));
        DB::flushQueryLog();

        $this->assertEquals([2, 8], [$data['used_count'], $data['remaining_count']]);
        $this->assertCount(1, $lessonQueries);

        // withUsedCount 로 같이 읽으면 응답을 만들 때 수업 수를 세지 않는다
        $loaded = PtTicket::query()->withUsedCount()->find($ticket->id);
        DB::flushQueryLog();
        PtTicketResource::make($loaded)->toArray($request);
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터를_지워도_센터를_가리키는_관계에서_이름이_보인다()
    {
        $membership = Membership::factory()->for($this->centerUser)->create();
        $centerName = $this->centerUser->center->name;

        $this->centerUser->center->delete();

        $this->assertEquals($centerName, $membership->fresh()->center->name);
        $this->assertEquals($centerName, $this->centerUser->fresh()->center->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_회원권은_시작한_회원권_중_종료일이_가장_늦은_것이다()
    {
        Membership::factory()->for($this->centerUser)->expired()->create();
        $alive = Membership::factory()->for($this->centerUser)->create(['started_on' => today()->subMonth()->toDateString(), 'ended_on' => today()->addDays(10)->toDateString()]);
        // 시작 전 재등록분과 환불한 회원권은 종료일이 더 늦어도 고르지 않는다
        Membership::factory()->for($this->centerUser)->create(['started_on' => today()->addDays(11)->toDateString(), 'ended_on' => today()->addMonths(3)->toDateString()]);
        Membership::factory()->for($this->centerUser)->refunded()->create(['ended_on' => today()->addYear()->toDateString()]);

        $this->assertEquals($alive->id, $this->centerUser->currentMembership->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 살아_있는_회원권이_없으면_가장_최근에_끝난_회원권이_지금_회원권이다()
    {
        Membership::factory()->for($this->centerUser)->create(['started_on' => today()->subMonths(3)->toDateString(), 'ended_on' => today()->subMonths(2)->toDateString()]);
        $latestEnded = Membership::factory()->for($this->centerUser)->create(['started_on' => today()->subMonth()->toDateString(), 'ended_on' => today()->subDay()->toDateString()]);

        $this->assertEquals($latestEnded->id, $this->centerUser->currentMembership->id);
        $this->assertEquals(0, $this->centerUser->currentMembership->isActive());

        // 시작 전인 회원권만 있으면 없다
        $notStartedOnly = CenterUser::factory()->create();
        Membership::factory()->for($notStartedOnly)->notStarted()->create();
        $this->assertNull($notStartedOnly->currentMembership);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_PT_이용권은_살아_있는_이용권_중_만료일이_가장_이른_것이다()
    {
        $later = PtTicket::factory()->for($this->centerUser)->create(['expired_on' => today()->addMonths(3)->toDateString()]);
        $earlier = PtTicket::factory()->for($this->centerUser)->create(['expired_on' => today()->addMonth()->toDateString()]);
        // 만료일이 더 이르지만 횟수를 다 쓴 이용권, 환불한 이용권은 고르지 않는다
        $exhausted = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 1, 'expired_on' => today()->addDays(3)->toDateString()]);
        Lesson::factory()->for($exhausted)->completed()->create();
        PtTicket::factory()->for($this->centerUser)->refunded()->create(['expired_on' => today()->addDays(2)->toDateString()]);

        $this->assertEquals($earlier->id, $this->centerUser->currentPtTicket->id);
        $this->assertNotEquals($later->id, $this->centerUser->currentPtTicket->id);

        $noTicket = CenterUser::factory()->create();
        PtTicket::factory()->for($noTicket)->expired()->create();
        $this->assertNull($noTicket->currentPtTicket);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 여러_명부_행의_지금_회원권과_PT_이용권을_한_번에_읽어도_행마다_맞게_고른다()
    {
        $other = CenterUser::factory()->create();
        $mine = Membership::factory()->for($this->centerUser)->create();
        $otherMembership = Membership::factory()->for($other)->create(['ended_on' => today()->addYear()->toDateString()]);
        $myTicket = PtTicket::factory()->for($this->centerUser)->create(['expired_on' => today()->addMonth()->toDateString()]);
        $otherTicket = PtTicket::factory()->for($other)->create(['expired_on' => today()->addMonths(2)->toDateString()]);

        $centerUsers = CenterUser::query()->with(['currentMembership', 'currentPtTicket'])->whereIn('id', [$this->centerUser->id, $other->id])->get()->keyBy('id');

        $this->assertEquals($mine->id, $centerUsers[$this->centerUser->id]->currentMembership->id);
        $this->assertEquals($otherMembership->id, $centerUsers[$other->id]->currentMembership->id);
        $this->assertEquals($myTicket->id, $centerUsers[$this->centerUser->id]->currentPtTicket->id);
        $this->assertEquals($otherTicket->id, $centerUsers[$other->id]->currentPtTicket->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장_가입_코드와_트레이너_코드는_헷갈리는_글자가_없는_5자리다()
    {
        for ($i = 0; $i < 200; $i++) {
            // 0, O, 1, I 를 뺀 영문 대문자와 숫자
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}$/', Center::generateCode());
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{5}$/', Trainer::generateTrainerCode());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 코드는_지운_행의_코드와도_겹치지_않게_다시_만든다()
    {
        Center::factory()->create(['code' => 'KS482'])->delete();
        Trainer::factory()->create(['trainer_code' => 'MS941'])->delete();

        $codes = ['KS482', 'AB234'];
        StringUtils::createCodesUsing(function () use (&$codes) {
            return array_shift($codes);
        });
        $this->assertEquals('AB234', Center::generateCode());

        $codes = ['MS941', 'CD567'];
        $this->assertEquals('CD567', Trainer::generateTrainerCode());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 입력한_코드는_대문자로_바꾸고_영문_숫자_밖의_글자를_뺀다()
    {
        $this->assertEquals('SF7K2P', StringUtils::normalizeCode('sf-7k2p'));
        $this->assertEquals('KS482', StringUtils::normalizeCode(' ks 482 '));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터를_만들면_운영_시간과_상담_시간이_8줄씩_생긴다()
    {
        $center = Center::factory()->create();

        $this->assertEquals(16, $center->hours()->count());

        foreach (CenterHourType::getValues() as $type) {
            $hours = $center->hours()->where('type', $type)->orderBy('id')->get(['day', 'start_time', 'end_time', 'is_closed'])->toArray();

            $this->assertEquals(CenterHour::DEFAULT_HOURS, $hours);
        }

        $this->assertEquals(8, $center->operationHours()->count());
        $this->assertEquals(8, $center->consultationHours()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터가_퇴사_처리되면_남은_ACTIVE_소속_중_가장_최근에_더한_센터로_바뀐다()
    {
        $trainer = Trainer::factory()->create();
        $current = CenterTrainer::factory()->for($trainer, 'trainer')->create(['created_at' => now()->subDays(10)]);
        $older = CenterTrainer::factory()->for($trainer, 'trainer')->create(['created_at' => now()->subDays(9)]);
        $newer = CenterTrainer::factory()->for($trainer, 'trainer')->create(['created_at' => now()->subDays(8)]);
        // 휴직, 퇴사 소속과 지워진 센터는 고르지 않는다
        CenterTrainer::factory()->for($trainer, 'trainer')->onLeave()->create(['created_at' => now()->subDays(7)]);
        CenterTrainer::factory()->for($trainer, 'trainer')->resigned()->create(['created_at' => now()->subDays(6)]);
        $deletedCenter = CenterTrainer::factory()->for($trainer, 'trainer')->create(['created_at' => now()->subDays(5)]);
        $deletedCenter->center->delete();
        $trainer->update(['center_id' => $current->center_id]);

        $current->update(['status' => CenterTrainerStatus::RESIGNED]);
        CenterTrainer::reassignCurrentCenter($trainer);

        $this->assertEquals($newer->center_id, $trainer->fresh()->center_id);
        $this->assertNotEquals($older->center_id, $trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터_소속을_지우고_남은_ACTIVE_소속이_없으면_지금_센터를_비운다()
    {
        $trainer = Trainer::factory()->create();
        $current = CenterTrainer::factory()->for($trainer, 'trainer')->create();
        CenterTrainer::factory()->for($trainer, 'trainer')->resigned()->create();
        $trainer->update(['center_id' => $current->center_id]);

        $current->delete();
        CenterTrainer::reassignCurrentCenter($trainer);

        $this->assertNull($trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터_소속이_남아_있고_퇴사가_아니면_지금_센터를_바꾸지_않는다()
    {
        $trainer = Trainer::factory()->create();
        $current = CenterTrainer::factory()->for($trainer, 'trainer')->onLeave()->create(['created_at' => now()->subDay()]);
        $other = CenterTrainer::factory()->for($trainer, 'trainer')->create();
        $trainer->update(['center_id' => $current->center_id]);

        // 다른 센터 소속이 퇴사 처리돼도 지금 센터는 그대로다. 휴직은 지금 센터에서 빠지지 않는다
        $other->update(['status' => CenterTrainerStatus::RESIGNED]);
        CenterTrainer::reassignCurrentCenter($trainer);

        $this->assertEquals($current->center_id, $trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_근무_센터를_더하면_그_센터가_지금_센터가_된다()
    {
        $trainer = Trainer::factory()->create(['center_id' => null]);

        $first = CenterTrainer::factory()->for($trainer, 'trainer')->create();
        CenterTrainer::reassignCurrentCenter($trainer);
        $this->assertEquals($first->center_id, $trainer->fresh()->center_id);

        // 지금 센터가 있으면 새로 더한 센터로 바꾸지 않는다
        CenterTrainer::factory()->for($trainer, 'trainer')->create(['created_at' => now()->addMinute()]);
        CenterTrainer::reassignCurrentCenter($trainer->fresh());
        $this->assertEquals($first->center_id, $trainer->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 가격과_결제_금액_칸은_10자리_금액을_담는다()
    {
        $price = 9999999999;

        $membershipProduct = MembershipProduct::factory()->create(['price' => $price]);
        $ptProduct = PtProduct::factory()->create(['price' => $price]);
        $membership = Membership::factory()->for($this->centerUser)->create(['price' => $price]);
        $ptTicket = PtTicket::factory()->for($this->centerUser)->create(['price' => $price]);
        $payment = Payment::factory()->for($this->centerUser)->create(['amount' => $price, 'refund_amount' => $price]);

        $this->assertEquals($price, $membershipProduct->fresh()->price);
        $this->assertEquals($price, $ptProduct->fresh()->price);
        $this->assertEquals($price, $membership->fresh()->price);
        $this->assertEquals($price, $ptTicket->fresh()->price);
        $this->assertEquals($price, $payment->fresh()->amount);
        $this->assertEquals($price, $payment->fresh()->refund_amount);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_상품의_회당_금액은_원_아래를_버린다()
    {
        $product = PtProduct::factory()->create(['price' => 1000000, 'lesson_count' => 3]);

        $this->assertEquals(333333, $product->getPricePerLesson());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하면_사유를_남기고_계정을_soft_delete_한다()
    {
        $user = User::factory()->create();

        $user->withdraw(WithdrawReason::PRICE);

        $this->assertSoftDeleted('users', ['id' => $user->id, 'withdraw_reason' => WithdrawReason::PRICE]);
        // 재가입 막기와 계정 복구에 쓰는 휴대폰 번호는 남는다
        $this->assertEquals($user->contact, User::withTrashed()->find($user->id)->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 사용자를_배열과_응답으로_바꿀_수_있다()
    {
        // 없는 Accessor 를 가리키던 $appends(img) 때문에 toArray 가 BadMethodCallException 을 던졌다
        $user = User::factory()->create();

        $this->assertEquals($user->id, $user->toArray()['id']);
        $this->assertNull(UserResource::make($user)->toArray(Request::create('/api/users/me'))['img']);
    }
}
