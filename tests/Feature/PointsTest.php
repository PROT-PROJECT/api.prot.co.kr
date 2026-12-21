<?php

namespace Tests\Feature;

use App\Enums\CheckInMethod;
use App\Enums\NotificationType;
use App\Enums\PointReason;
use App\Models\Center;
use App\Models\CenterTossKey;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Coupon;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PointHistory;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

class PointsTest extends BaseTestCase
{
    private const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-01-05 09:00:00'));

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
    }

    private function attend(string $date, ?CenterUser $centerUser = null): ?CheckIn
    {
        $this->travelTo(Carbon::parse("{$date} 19:42:00"));

        return ($centerUser ?? $this->centerUser)->refresh()->checkIn(CheckInMethod::QR);
    }

    private function attendDays(array $dates): void
    {
        foreach ($dates as $date) {
            $this->attend($date);
        }
    }

    private function weekDates(string $monday, int $count = 3): array
    {
        return collect(range(0, $count - 1))->map(fn (int $day) => Carbon::parse($monday)->addDays($day)->toDateString())->all();
    }

    private function setPointEnabled(int $isPointEnabled)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center/point', ['is_point_enabled' => $isPointEnabled]);
    }

    private function getPoints()
    {
        return $this->actingAs($this->user)->json('get', '/api/points');
    }

    private function adjust(array $data)
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/points/adjustments', [
            'center_user_id' => $this->centerUser->id,
            'memo' => '출석 누락 보정',
            ...$data,
        ]);
    }

    private function exchange(Coupon $coupon, ?string $exchangeKey = null)
    {
        return $this->actingAs($this->user)->json('post', "/api/coupons/{$coupon->id}/exchange", ['exchange_key' => $exchangeKey ?? (string) Str::uuid()]);
    }

    private function balance(): int
    {
        return (int) $this->getPoints()->assertStatus(200)->json('data.balance');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_번도_켠_적_없는_센터에서_출석하면_XP_만_쌓이고_포인트_쿠폰_메뉴를_숨긴다()
    {
        $checkIn = $this->attend('2026-01-05');

        $this->assertFalse($checkIn->reward->isPointEnabled);
        $this->assertEquals([10, 0, null], [$checkIn->reward->checkInXp, $checkIn->reward->checkInPoint, $checkIn->reward->pointBalance]);
        $this->assertEquals(0, PointHistory::query()->count());

        $this->getPoints()
            ->assertStatus(200)
            ->assertJsonPath('data.is_point_enabled', 0)
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.available_coupon_count', 0)
            ->assertJsonPath('data.is_menu_visible', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트_제공을_켠_뒤_출석부터_100P_를_쌓고_켜기_전_출석은_소급하지_않는다()
    {
        $this->attend('2026-01-05');

        $this->setPointEnabled(1)->assertStatus(200)->assertJsonPath('data.is_point_enabled', 1);
        $this->assertEquals(1, $this->gangnam->refresh()->is_point_enabled);
        $this->assertEquals(0, PointHistory::query()->count());

        $checkIn = $this->attend('2026-01-06');
        $this->assertEquals([100, 0, 100], [$checkIn->reward->checkInPoint, $checkIn->reward->bonusPoint, $checkIn->reward->pointBalance]);

        $lot = PointHistory::query()->sole();
        $this->assertEquals(
            [$this->user->id, $this->gangnam->id, PointReason::CHECK_IN, 100, 100, '2027-01-06', $checkIn->id],
            [$lot->user_id, $lot->center_id, $lot->reason, $lot->point, $lot->remaining_point, $lot->expires_on, $lot->check_in_id]
        );

        $this->getPoints()->assertJsonPath('data.is_point_enabled', 1)->assertJsonPath('data.balance', 100)->assertJsonPath('data.is_menu_visible', 1);
        $this->actingAs($this->user)->json('get', '/api/points/histories')
            ->assertStatus(200)
            ->assertJsonPath('data.0.reason', PointReason::CHECK_IN)
            ->assertJsonPath('data.0.reason_label', '센터 체크인')
            ->assertJsonPath('data.0.point', 100)
            ->assertJsonPath('data.0.expires_on', '2027-01-06');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 켠_센터에서_매주_3일씩_4주_출석하면_1900P_다()
    {
        $this->setPointEnabled(1)->assertStatus(200);

        foreach (['2026-01-05', '2026-01-12', '2026-01-19', '2026-01-26'] as $monday) {
            $this->attendDays($this->weekDates($monday));
        }

        $this->assertEquals(1900, $this->balance());
        $this->assertEquals([PointReason::CHECK_IN => 1200, PointReason::STREAK_TWO_WEEKS => 200, PointReason::STREAK_FOUR_WEEKS => 500], PointHistory::query()
            ->get()
            ->groupBy('reason')
            ->map(fn ($histories) => (int) $histories->sum('point'))
            ->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트는_적립한_센터에서만_쌓고_쓴다()
    {
        $this->setPointEnabled(1)->assertStatus(200);
        $this->yeoksam->update(['is_point_enabled' => 1]);
        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);

        $this->attend('2026-01-05');
        $this->assertFalse($this->attend('2026-01-05', $yeoksamCenterUser)->reward->isRewarded());
        $this->attend('2026-01-06', $yeoksamCenterUser);

        $this->assertEquals(100, $this->balance());
        $this->user->update(['center_id' => $this->yeoksam->id]);
        $this->assertEquals(100, $this->balance());
        $this->assertEquals([[$this->gangnam->id, 100], [$this->yeoksam->id, 100]], PointHistory::query()->orderBy('id')->get()->map(fn (PointHistory $history) => [$history->center_id, $history->point])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 적립한_지_1년이_지난_포인트는_잔액에서_빠지고_내역에_소멸로_남는다()
    {
        $this->setPointEnabled(1)->assertStatus(200);
        $this->attend('2026-01-05');
        $this->attend('2026-01-06');

        $this->travelTo(Carbon::parse('2027-01-04 23:59:59'));
        $this->assertEquals(200, $this->balance());

        $this->travelTo(Carbon::parse('2027-01-05 00:00:00'));
        $this->assertEquals(100, $this->balance());

        $this->travelTo(Carbon::parse('2027-01-05 00:10:00'));
        $this->artisan('points:expire')->assertExitCode(0);
        $this->artisan('points:expire')->assertExitCode(0);

        $expired = PointHistory::query()->where('reason', PointReason::EXPIRE)->sole();
        $this->assertEquals([-100, 0, null], [$expired->point, $expired->remaining_point, $expired->expires_on]);
        $this->assertEquals([0, 100], PointHistory::query()->where('reason', PointReason::CHECK_IN)->orderBy('id')->pluck('remaining_point')->all());

        $this->actingAs($this->user)->json('get', '/api/points/histories')
            ->assertJsonPath('data.0.reason', PointReason::EXPIRE)
            ->assertJsonPath('data.0.reason_label', '소멸')
            ->assertJsonPath('data.0.point', -100);
        $this->assertEquals(100, $this->balance());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 교환하면_먼저_적립된_포인트부터_차감하고_남은_포인트의_소멸일은_나중_적립일로부터_1년이다()
    {
        $this->setPointEnabled(1)->assertStatus(200);
        $this->adjust(['point' => 300])->assertStatus(200);
        $this->travelTo(Carbon::parse('2026-06-10 10:00:00'));
        $this->adjust(['point' => 300])->assertStatus(200);

        $coupon = Coupon::factory()->create(['center_id' => $this->gangnam->id, 'name' => 'PT 4,000원 할인권', 'required_point' => 400, 'discount_amount' => 4000]);
        $this->exchange($coupon)->assertStatus(200)->assertJsonPath('data.balance', 200);

        $this->assertEquals([[300, 0, '2027-01-05'], [300, 200, '2027-06-10']], PointHistory::query()->where('point', '>', 0)->orderBy('id')->get()
            ->map(fn (PointHistory $lot) => [$lot->point, $lot->remaining_point, $lot->expires_on])->all());
        $this->assertEquals(-400, PointHistory::query()->where('reason', PointReason::COUPON_EXCHANGE)->sole()->point);

        $this->actingAs($this->user)->json('get', '/api/points/histories')
            ->assertJsonPath('data.0.reason_label', 'PT 4,000원 할인권 교환')
            ->assertJsonPath('data.0.point', -400)
            ->assertJsonPath('data.0.remaining_point', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트_제공을_끄면_그_뒤_출석은_쌓지_않고_교환을_막으며_다시_켜면_교환할_수_있다()
    {
        $coupon = Coupon::factory()->create(['center_id' => $this->gangnam->id, 'required_point' => 100, 'discount_amount' => 1000]);
        $this->setPointEnabled(1)->assertStatus(200);
        $this->attend('2026-01-05');

        $this->setPointEnabled(0)->assertStatus(200)->assertJsonPath('data.is_point_enabled', 0);
        $checkIn = $this->attend('2026-01-06');
        $this->assertTrue($checkIn->reward->isRewarded());
        $this->assertEquals([0, null], [$checkIn->reward->checkInPoint, $checkIn->reward->pointBalance]);

        $this->getPoints()
            ->assertJsonPath('data.is_point_enabled', 0)
            ->assertJsonPath('data.balance', 100)
            ->assertJsonPath('data.is_menu_visible', 1)
            ->assertJsonPath('data.disabled_message', '포인트를 사용할 수 없는 매장입니다.');
        $this->actingAs($this->user)->json('get', '/api/coupons')
            ->assertStatus(200)
            ->assertJsonPath('data.is_point_enabled', 0)
            ->assertJsonPath('data.coupons.0.exchange_rejected_message', '포인트를 사용할 수 없는 매장입니다.');
        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', '포인트를 사용할 수 없는 매장입니다.');
        $this->assertEquals(100, $this->balance());

        $this->setPointEnabled(1)->assertStatus(200);
        $this->exchange($coupon)->assertStatus(200)->assertJsonPath('data.balance', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 직원이_포인트를_조정하면_사유_처리자_시각이_남고_회원_내역에도_보인다()
    {
        $this->travelTo(Carbon::parse('2026-01-05 14:30:00'));
        $this->adjust(['point' => 500])
            ->assertStatus(200)
            ->assertJsonPath('data.point_balance', 500)
            ->assertJsonPath('data.point_history.reason_label', '직원 조정: 출석 누락 보정')
            ->assertJsonPath('data.point_history.owner_name', '박지훈');

        $history = PointHistory::query()->sole();
        $this->assertEquals(
            [PointReason::ADJUST, 500, 500, '2027-01-05', '출석 누락 보정', $this->owner->id, '2026-01-05 14:30:00'],
            [$history->reason, $history->point, $history->remaining_point, $history->expires_on, $history->memo, $history->owner_id, Carbon::parse($history->created_at)->format('Y-m-d H:i:s')]
        );

        $this->actingAs($this->user)->json('get', '/api/points/histories')
            ->assertJsonPath('data.0.reason_label', '직원 조정: 출석 누락 보정')
            ->assertJsonMissingPath('data.0.owner_name');
        $ownerHistory = $this->actingAs($this->owner)->json('get', "/api/owner/points/center-users/{$this->centerUser->id}/histories")
            ->assertStatus(200)
            ->assertJsonPath('data.0.owner_name', '박지훈')
            ->json('data.0');
        $this->assertTrue(Carbon::parse($ownerHistory['created_at'])->equalTo(Carbon::parse('2026-01-05 14:30:00')));

        $this->adjust(['point' => -600, 'memo' => '잘못 적립한 포인트 회수'])->assertStatus(403)->assertJsonPath('message', '회원의 포인트 잔액(500 P)보다 많이 뺄 수 없습니다.');
        $this->adjust(['point' => -200, 'memo' => '잘못 적립한 포인트 회수'])->assertStatus(200)->assertJsonPath('data.point_balance', 300);
        $this->assertEquals(300, PointHistory::query()->where('point', '>', 0)->sole()->remaining_point);

        $this->adjust(['point' => 100, 'memo' => ''])->assertStatus(422)->assertJsonValidationErrors('memo');
        $this->adjust(['point' => 0])->assertStatus(422)->assertJsonValidationErrors('point');
        $this->adjust(['point' => '백'])->assertStatus(422)->assertJsonValidationErrors('point');

        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => User::factory()->create()->id]);
        $unlinkedCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => null]);
        $this->adjust(['point' => 100, 'center_user_id' => $yeoksamCenterUser->id])->assertStatus(403)->assertJsonPath('message', '회원앱 계정과 이어진 지금 헬스장 회원만 포인트를 조정할 수 있습니다.');
        $this->adjust(['point' => 100, 'center_user_id' => $unlinkedCenterUser->id])->assertStatus(403)->assertJsonPath('message', '회원앱 계정과 이어진 지금 헬스장 회원만 포인트를 조정할 수 있습니다.');
        $this->actingAs($this->owner)->json('get', "/api/owner/points/center-users/{$yeoksamCenterUser->id}/histories")->assertStatus(403)->assertJsonPath('message', '자기 헬스장 앱 회원의 포인트만 볼 수 있습니다.');
        $this->assertEquals(2, PointHistory::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_웹_회원별_포인트_목록은_잔액이_많은_회원부터_쌓은_포인트와_쓴_포인트를_보여준다()
    {
        $this->setPointEnabled(1)->assertStatus(200);
        $kimSeoyeon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => User::factory()->create()->id, 'name' => '김서연']);
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => null, 'name' => '최다은']);

        $this->adjust(['point' => 300])->assertStatus(200);
        $this->adjust(['point' => 1000, 'center_user_id' => $kimSeoyeon->id])->assertStatus(200);
        $coupon = Coupon::factory()->create(['center_id' => $this->gangnam->id, 'required_point' => 200]);
        $this->exchange($coupon)->assertStatus(200);
        $this->adjust(['point' => -50, 'memo' => '잘못 적립한 포인트 회수'])->assertStatus(200);

        $this->actingAs($this->owner)->json('get', '/api/owner/points')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.name', '김서연')
            ->assertJsonPath('data.0.point_balance', 1000)
            ->assertJsonPath('data.1.name', '이지훈')
            ->assertJsonPath('data.1.point_balance', 50)
            ->assertJsonPath('data.1.earned_point', 300)
            ->assertJsonPath('data.1.used_point', 250)
            ->assertJsonPath('data.1.expired_point', 0);

        $this->actingAs($this->owner)->json('get', '/api/owner/points', ['word' => '지훈'])->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', '이지훈');
        $this->actingAs($this->owner)->json('get', '/api/owner/points/summary')->assertStatus(200)->assertJsonPath('data.total_balance', 1050);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 소멸_30일_전에_소멸하는_달마다_한_번_알리고_포인트_화면에_소멸_예정_포인트와_날짜를_보여준다()
    {
        $this->setPointEnabled(1)->assertStatus(200);
        $this->attendDays([...$this->weekDates('2026-01-05'), '2026-01-20', '2026-02-02']);

        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $this->getPoints()->assertJsonPath('data.expiring_point', 0)->assertJsonPath('data.expiring_on', null);
        $this->artisan('points:notify-expiring')->assertExitCode(0);
        $this->assertEquals(0, Notification::query()->count());

        $this->travelTo(Carbon::parse('2026-12-06 10:00:00'));
        $this->getPoints()->assertJsonPath('data.expiring_point', 100)->assertJsonPath('data.expiring_on', '2027-01-05');
        foreach (CarbonPeriod::create('2026-12-06', '2027-01-02') as $date) {
            $this->travelTo($date->copy()->setTime(10, 0));
            $this->artisan('points:notify-expiring')->assertExitCode(0);
        }

        $notification = Notification::query()->sole();
        $this->assertEquals(
            [$this->user->id, NotificationType::POINT_EXPIRING, '곧 소멸되는 포인트가 있어요', '스트롱핏 강남점에서 적립한 400 P가 1월 5일부터 1월 20일까지 차례로 소멸돼요. 소멸 전에 쿠폰으로 교환해보세요.'],
            [$notification->account_id, $notification->type, $notification->title, $notification->message]
        );
        $this->actingAs($this->user)->json('get', '/api/notifications')->assertStatus(200)
            ->assertJsonPath('data.0.url', "/mypage/points?center_id={$this->gangnam->id}")
            ->assertJsonPath('data.0.center_id', null);

        $this->gangnam->update(['is_point_enabled' => 0]);
        $this->travelTo(Carbon::parse('2027-01-03 10:00:00'));
        $this->getPoints()->assertJsonPath('data.expiring_point', 500)->assertJsonPath('data.expiring_on', '2027-01-05');
        $this->artisan('points:notify-expiring')->assertExitCode(0);

        $this->assertEquals(
            ['스트롱핏 강남점에서 적립한 400 P가 1월 5일부터 1월 20일까지 차례로 소멸돼요. 소멸 전에 쿠폰으로 교환해보세요.', '스트롱핏 강남점에서 적립한 100 P가 2월 2일에 소멸돼요.'],
            Notification::query()->orderBy('id')->pluck('message')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_앱_결제를_받는_센터만_포인트_제공을_켤_수_있고_토스페이먼츠_키를_해제하면_꺼진다()
    {
        config(['app.client_url' => self::PROD_CLIENT_URL]);

        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.is_point_enabled', 0)->assertJsonPath('data.can_enable_point', 0);
        $this->setPointEnabled(1)->assertStatus(403)->assertJsonPath('message', '회원앱 결제를 받는 센터만 포인트를 제공할 수 있습니다. 설정에서 토스페이먼츠 연동 키를 먼저 등록해주세요.');
        $this->assertEquals(0, $this->gangnam->refresh()->is_point_enabled);
        $this->setPointEnabled(0)->assertStatus(200);

        CenterTossKey::factory()->create(['center_id' => $this->gangnam->id]);
        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertJsonPath('data.can_enable_point', 1);
        $this->setPointEnabled(1)->assertStatus(200)->assertJsonPath('data.is_point_enabled', 1);

        $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key')->assertStatus(200)->assertJsonPath('data.is_point_enabled', 0);
        $this->assertEquals(0, $this->gangnam->refresh()->is_point_enabled);

        $this->actingAs($this->user)->json('get', "/api/centers/{$this->gangnam->id}")->assertStatus(200)->assertJsonMissingPath('data.can_enable_point');
        $this->setPointEnabled(2)->assertStatus(422)->assertJsonValidationErrors('is_point_enabled');
    }
}
