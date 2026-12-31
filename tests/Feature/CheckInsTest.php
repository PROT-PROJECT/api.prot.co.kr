<?php

namespace Tests\Feature;

use App\Enums\CheckInMethod;
use App\Enums\MemberTitle;
use App\Enums\WorkoutType;
use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Models\Workout;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

class CheckInsTest extends BaseTestCase
{
    const BEACON_UUID = 'E2C56DB5-DFFB-48D2-B060-D0F5A71096E0';

    const OTHER_BEACON_UUID = 'FDA50693-A4E2-4FB1-AFCF-C6EB07647825';

    private Center $gangnam;

    private Center $yeoksam;

    private CenterUser $centerUser;

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-14 20:00:00'));

        $owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점', 'beacon_uuid' => self::BEACON_UUID, 'beacon_major' => 1]);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점', 'beacon_uuid' => self::BEACON_UUID, 'beacon_major' => 2]);
        $owner->update(['center_id' => $this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id, 'location_agreed_at' => '2026-05-01 10:00:00']);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);
        TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->centerUser->id]);
    }

    private function checkIn(array $overrides = [])
    {
        return $this->json('post', '/api/check-ins', [
            'beacon_uuid' => self::BEACON_UUID,
            'beacon_major' => 1,
            ...$overrides,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 위치_동의가_없거나_철회한_회원은_비콘으로_체크인할_수_없다()
    {
        $this->user->update(['location_agreed_at' => null]);

        $this->checkIn()->assertStatus(403)->assertJsonPath('message', CheckIn::LOCATION_AGREEMENT_REQUIRED_MESSAGE);
        $this->assertDatabaseCount('check_ins', 0);
    }

    private function checkInWithCode($checkInCode)
    {
        return $this->json('post', '/api/check-ins', ['check_in_code' => $checkInCode]);
    }

    private function getCheckIns(array $query = [])
    {
        return $this->json('get', '/api/check-ins', $query);
    }

    private function createCheckIn(Carbon $checkedInAt, ?Carbon $checkedOutAt = null, ?CenterUser $centerUser = null): CheckIn
    {
        return CheckIn::factory()->for($centerUser ?? $this->centerUser)->at($checkedInAt, $checkedOutAt)->create();
    }

    private function createAliveMembership(?CenterUser $centerUser = null): Membership
    {
        return Membership::factory()->for($centerUser ?? $this->centerUser)->create();
    }

    private function assertNoCheckIn(): void
    {
        $this->assertEquals(0, CheckIn::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_체크인할_수_있다()
    {
        $this->fakeFcm();
        $this->createAliveMembership();

        $otherTrainer = Trainer::factory()->create();
        TrainerUser::factory()->create(['trainer_id' => $otherTrainer->id, 'center_user_id' => $this->centerUser->id]);
        $unrelatedTrainer = Trainer::factory()->create();
        PushToken::factory()->for($this->trainer, 'account')->create();
        $this->assertEquals($this->user->id, $this->trainer->id);
        PushToken::factory()->for($this->user, 'account')->create();

        $response = $this->checkIn(['beacon_uuid' => Str::lower(self::BEACON_UUID)])
            ->assertStatus(200)
            ->assertJsonPath('data.center_user_id', $this->centerUser->id)
            ->assertJsonPath('data.checked_in_on', '2026-05-14')
            ->assertJsonPath('data.checked_in_at', '2026-05-14 20:00:00')
            ->assertJsonPath('data.checked_out_at', null)
            ->assertJsonPath('data.is_auto_checked_out', 0);

        $checkIn = CheckIn::query()->sole();
        $this->assertEquals($response->json('data.id'), $checkIn->id);
        $this->assertEquals($this->gangnam->id, $checkIn->center_id);
        $this->assertEquals($this->centerUser->id, $checkIn->center_user_id);
        $this->assertEquals('2026-05-14 20:00:00', $checkIn->checked_in_at);
        $this->assertEquals('2026-05-14', $checkIn->checked_in_on);
        $this->assertNull($checkIn->checked_out_at);
        $this->assertNull($checkIn->beacon_minor);
        $this->assertNull($checkIn->beacon_rssi);

        $this->assertEquals(10, $this->user->refresh()->xp);
        $this->assertEquals(1, $this->user->attendance_count);

        $notifications = Notification::query()->where('type', NotificationType::CHECK_IN)->orderBy('account_id')->get();
        $this->assertEquals([$this->trainer->id, $otherTrainer->id], $notifications->pluck('account_id')->all());
        $this->assertEquals([$this->trainer->getMorphClass()], $notifications->pluck('account_type')->unique()->values()->all());
        $this->assertFalse($notifications->contains('account_id', $unrelatedTrainer->id));
        $this->assertEquals(0, $this->user->notifications()->count());
        $this->assertEquals($this->centerUser->name, $notifications->first()->title);
        $this->assertEquals('체크인했어요', $notifications->first()->message);
        $this->assertEquals($checkIn->getMorphClass(), $notifications->first()->notifiable_type);
        $this->assertEquals($checkIn->id, $notifications->first()->notifiable_id);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_비콘으로_체크인하면_감지한_비콘의_minor와_신호_세기가_남는다()
    {
        $this->fakeFcm();
        $this->createAliveMembership();

        $this->post('/api/check-ins', ['beacon_uuid' => self::BEACON_UUID, 'beacon_major' => '1', 'beacon_minor' => '19641', 'beacon_rssi' => '-64'], ['Accept' => 'application/json'])
            ->assertStatus(200);

        $checkIn = CheckIn::query()->sole();
        $this->assertEquals(CheckInMethod::BEACON, $checkIn->method);
        $this->assertEquals(19641, $checkIn->beacon_minor);
        $this->assertEquals(-64, $checkIn->beacon_rssi);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_헬스장_비콘으로_체크인할_수_없다()
    {
        $this->createAliveMembership();

        $this->checkIn(['beacon_major' => 2])
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 비콘이 아닙니다.');

        $this->checkIn(['beacon_uuid' => self::OTHER_BEACON_UUID])
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 비콘이 아닙니다.');

        $this->checkIn(['beacon_major' => null])
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 비콘이 아닙니다.');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_비콘_UUID_가_없는_센터에서_비콘으로_체크인할_수_없다()
    {
        $this->createAliveMembership();

        $this->gangnam->update(['beacon_uuid' => null]);

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장에 체크인 비콘이 없습니다.');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_비콘이_없는_지금_헬스장_체크인_QR_코드로_체크인할_수_있다()
    {
        $this->fakeFcm();
        $this->createAliveMembership();
        $this->removeGangnamBeacon();

        $this->checkInWithCode($this->gangnam->check_in_code)
            ->assertStatus(200)
            ->assertJsonPath('data.method', CheckInMethod::QR)
            ->assertJsonPath('data.checked_in_on', '2026-05-14');

        $checkIn = CheckIn::query()->sole();
        $this->assertEquals(CheckInMethod::QR, $checkIn->method);
        $this->assertEquals($this->gangnam->id, $checkIn->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_QR_코드로_체크인하면_비콘_값을_같이_보내도_남기지_않는다()
    {
        $this->fakeFcm();
        $this->createAliveMembership();
        $this->removeGangnamBeacon();

        $this->json('post', '/api/check-ins', ['check_in_code' => $this->gangnam->check_in_code, 'beacon_minor' => 19641, 'beacon_rssi' => -64])
            ->assertStatus(200)
            ->assertJsonPath('data.method', CheckInMethod::QR);

        $checkIn = CheckIn::query()->sole();
        $this->assertNull($checkIn->beacon_minor);
        $this->assertNull($checkIn->beacon_rssi);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_비콘이_있는_헬스장에서는_체크인_QR_코드로_체크인할_수_없다()
    {
        $this->createAliveMembership();

        $this->checkInWithCode($this->gangnam->check_in_code)
            ->assertStatus(403)
            ->assertJsonPath('message', '이 헬스장은 앱에서 비콘으로 체크인합니다.');

        $this->assertNoCheckIn();

        $this->fakeFcm();
        $this->checkIn()->assertStatus(200)->assertJsonPath('data.method', CheckInMethod::BEACON);
        $this->assertEquals(CheckInMethod::BEACON, CheckIn::query()->sole()->method);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_비콘을_등록하면_체크인_QR_로_체크인할_수_없고_등록을_해제하면_체크인할_수_있다()
    {
        $this->createAliveMembership();
        $this->removeGangnamBeacon();
        $owner = $this->gangnam->owner;

        $this->actingAs($owner)->json('patch', '/api/owner/center/beacon', ['beacon_uuid' => self::OTHER_BEACON_UUID, 'beacon_major' => 7])->assertStatus(200);

        $this->actingAs($this->user);
        $this->checkInWithCode($this->gangnam->check_in_code)
            ->assertStatus(403)
            ->assertJsonPath('message', '이 헬스장은 앱에서 비콘으로 체크인합니다.');
        $this->assertNoCheckIn();

        $this->actingAs($owner)->json('delete', '/api/owner/center/beacon')->assertStatus(200);

        $this->fakeFcm();
        $this->actingAs($this->user);
        $this->checkInWithCode($this->gangnam->check_in_code)->assertStatus(200)->assertJsonPath('data.method', CheckInMethod::QR);
        $this->assertEquals(CheckInMethod::QR, CheckIn::query()->sole()->method);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_헬스장이나_다시_발급하기_전_QR_코드로_체크인할_수_없다()
    {
        $this->createAliveMembership();
        $this->removeGangnamBeacon();

        $this->checkInWithCode($this->yeoksam->check_in_code)
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 체크인 QR 코드가 아닙니다.');

        $oldCode = $this->gangnam->check_in_code;
        $this->actingAs($this->gangnam->owner)->json('patch', '/api/owner/center/check-in-code')->assertStatus(200);
        $this->forgetLogin();
        $this->actingAs($this->user);

        $this->checkInWithCode($oldCode)
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 체크인 QR 코드가 아닙니다.');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_숫자나_비콘과_같이_보낸_QR_코드로_체크인할_수_없다()
    {
        $this->createAliveMembership();

        $this->checkInWithCode(0)->assertStatus(422)->assertJsonValidationErrors('check_in_code');

        $this->checkIn(['check_in_code' => $this->gangnam->check_in_code])->assertStatus(422)->assertJsonValidationErrors('beacon_uuid');

        $this->json('post', '/api/check-ins', [])->assertStatus(422)->assertJsonValidationErrors(['beacon_uuid', 'check_in_code']);

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_체크인_QR_코드를_보고_다시_발급할_수_있다()
    {
        $owner = $this->gangnam->owner;
        $oldCode = $this->gangnam->check_in_code;
        $this->assertEquals(Center::CHECK_IN_CODE_LENGTH, Str::length($oldCode));

        $this->actingAs($owner)->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.check_in_code', $oldCode);

        $response = $this->json('patch', '/api/owner/center/check-in-code')->assertStatus(200);

        $newCode = $this->gangnam->refresh()->check_in_code;
        $this->assertNotEquals($oldCode, $newCode);
        $response->assertJsonPath('data.check_in_code', $newCode);
        $this->assertEquals($this->yeoksam->check_in_code, $this->yeoksam->refresh()->check_in_code);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_응답에는_체크인_QR_코드가_없다()
    {
        $this->json('get', "/api/centers/{$this->gangnam->id}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.check_in_code');
    }

    private function removeGangnamBeacon(): void
    {
        $this->gangnam->update(['beacon_uuid' => null, 'beacon_major' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_비콘_번호를_비운_센터에서_그_UUID_비콘이면_체크인할_수_있다()
    {
        $this->createAliveMembership();

        $this->gangnam->update(['beacon_uuid' => self::OTHER_BEACON_UUID, 'beacon_major' => null]);

        $this->checkIn(['beacon_uuid' => Str::lower(self::OTHER_BEACON_UUID), 'beacon_major' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.method', CheckInMethod::BEACON);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_비콘_값이_없거나_범위_밖이면_체크인할_수_없다()
    {
        $this->createAliveMembership();

        $this->json('post', '/api/check-ins')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['beacon_uuid'])
            ->assertJsonMissingValidationErrors(['beacon_major', 'beacon_minor', 'beacon_rssi']);

        foreach ([-1, 65536, 'abc'] as $beaconMajor) {
            $this->checkIn(['beacon_major' => $beaconMajor])->assertStatus(422)->assertJsonValidationErrors('beacon_major');
        }
        $this->checkIn(['beacon_uuid' => 0])->assertStatus(422)->assertJsonValidationErrors('beacon_uuid');

        foreach ([-1, 65536, 'abc'] as $beaconMinor) {
            $this->checkIn(['beacon_minor' => $beaconMinor])->assertStatus(422)->assertJsonValidationErrors('beacon_minor');
        }
        foreach ([-128, 0, 'abc'] as $beaconRssi) {
            $this->checkIn(['beacon_rssi' => $beaconRssi])->assertStatus(422)->assertJsonValidationErrors('beacon_rssi');
        }

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_횟수를_다_쓴_PT_이용권으로_체크인할_수_없다()
    {
        $exhaustedTicket = PtTicket::factory()->for($this->centerUser)->create(['lesson_count' => 1]);
        Lesson::factory()->for($exhaustedTicket)->create();

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        Membership::factory()->for($this->centerUser)->refunded()->create();
        PtTicket::factory()->for($this->centerUser)->refunded()->create();

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_PT_이용권만으로는_체크인할_수_없다()
    {
        PtTicket::factory()->for($this->centerUser)->create();
        PtTicket::factory()->for($this->centerUser)->create(['expired_on' => PtTicket::NO_END]);

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_회원권과_PT_이용권이_없으면_체크인할_수_없다()
    {
        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->createAliveMembership()->delete();

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_기간이_끝난_회원권으로_체크인할_수_없다()
    {
        Membership::factory()->for($this->centerUser)->create(['started_on' => '2026-02-14', 'ended_on' => '2026-05-13']);
        PtTicket::factory()->for($this->centerUser)->create(['started_on' => '2025-11-14', 'expired_on' => '2026-05-13']);

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        Membership::query()->delete();
        PtTicket::query()->delete();
        Membership::factory()->for($this->centerUser)->create(['started_on' => '2026-05-15', 'ended_on' => '2026-08-14']);

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_회원권으로_체크인할_수_없다()
    {
        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->createAliveMembership($yeoksamCenterUser);
        PtTicket::factory()->for($yeoksamCenterUser)->create();

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '등록된 회원권이 없어요');

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고르지_않았으면_체크인할_수_없다()
    {
        $this->createAliveMembership();
        $this->user->update(['center_id' => null]);

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $newUser = User::factory()->create(['center_id' => $this->gangnam->id]);

        $this->actingAs($newUser)->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->assertNoCheckIn();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_하루에_한_번만_체크인할_수_있다()
    {
        $this->createAliveMembership();
        $todayCheckIn = $this->createCheckIn(today()->setTime(10, 0), today()->setTime(11, 30));

        $this->checkIn()
            ->assertStatus(403)
            ->assertJsonPath('message', '오늘은 이미 체크인했습니다.');
        $this->assertEquals(1, CheckIn::query()->count());

        $todayCheckIn->delete();
        $this->createCheckIn(today()->subDay()->setTime(19, 42));

        $this->checkIn()->assertStatus(200)->assertJsonPath('data.checked_in_on', '2026-05-14');
        $this->assertEquals(2, CheckIn::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_동시에_체크인해도_하루에_한_건만_생긴다()
    {
        $this->createAliveMembership();

        $this->checkIn()->assertStatus(200);
        $this->checkIn()->assertStatus(403)->assertJsonPath('message', '오늘은 이미 체크인했습니다.');
        $this->assertEquals(1, CheckIn::query()->count());

        $this->expectException(QueryException::class);
        $this->createCheckIn(now()->subMinute());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 체크인_요청은_퇴장한_방문을_이어가지_않는다()
    {
        $this->createAliveMembership();
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-14 19:00:00'), Carbon::parse('2026-05-14 19:50:00'));

        $this->checkIn()->assertStatus(403)->assertJsonPath('message', '오늘은 이미 체크인했습니다.');

        $this->assertDatabaseHas('check_ins', ['id' => $checkIn->id, 'checked_out_at' => '2026-05-14 19:50:00', 'is_auto_checked_out' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 체크인_응답에는_출석_완료_화면이_쓰는_XP_와_칭호가_실린다()
    {
        $this->createAliveMembership();

        $this->checkIn()
            ->assertStatus(200)
            ->assertJsonPath('data.reward.is_rewarded', 1)
            ->assertJsonPath('data.reward.check_in_xp', 10)
            ->assertJsonPath('data.reward.bonus_weeks', null)
            ->assertJsonPath('data.reward.bonus_xp', 0)
            ->assertJsonPath('data.reward.is_point_enabled', 0)
            ->assertJsonPath('data.reward.check_in_point', 0)
            ->assertJsonPath('data.reward.point_balance', null)
            ->assertJsonPath('data.reward.previous_xp', 0)
            ->assertJsonPath('data.reward.xp', 10)
            ->assertJsonPath('data.reward.is_first_check_in', 1)
            ->assertJsonPath('data.reward.is_return', 0)
            ->assertJsonPath('data.reward.new_title', MemberTitle::STARTER)
            ->assertJsonPath('data.reward.title', MemberTitle::STARTER)
            ->assertJsonPath('data.reward.next_title', MemberTitle::HELLINI)
            ->assertJsonPath('data.reward.next_title_xp', 30)
            ->assertJsonPath('data.reward.goal_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.reward.remaining_check_ins', 6)
            ->assertJsonPath('data.reward.earned_title_count', 1)
            ->assertJsonPath('data.reward.title_count', 7);

        $this->yeoksam->update(['is_point_enabled' => 1]);
        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->createAliveMembership($yeoksamCenterUser);
        $this->user->refresh()->update(['center_id' => $this->yeoksam->id]);

        $this->checkIn(['beacon_major' => 2])
            ->assertStatus(200)
            ->assertJsonPath('data.reward.is_rewarded', 0)
            ->assertJsonPath('data.reward.check_in_xp', 0)
            ->assertJsonPath('data.reward.check_in_point', 0)
            ->assertJsonPath('data.reward.is_point_enabled', 1)
            ->assertJsonPath('data.reward.point_balance', 0)
            ->assertJsonPath('data.reward.xp', 10)
            ->assertJsonPath('data.reward.new_title', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트_제공을_켠_센터의_체크인_응답에는_적립한_포인트와_잔액이_실린다()
    {
        $this->createAliveMembership();
        $this->gangnam->update(['is_point_enabled' => 1]);

        $this->checkIn()
            ->assertStatus(200)
            ->assertJsonPath('data.reward.is_point_enabled', 1)
            ->assertJsonPath('data.reward.check_in_point', 100)
            ->assertJsonPath('data.reward.bonus_point', 0)
            ->assertJsonPath('data.reward.point_balance', 100);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 출석_기록에는_그_출석으로_받은_XP_와_포인트와_보너스_주가_실린다()
    {
        $this->gangnam->update(['is_point_enabled' => 1]);

        foreach (['2026-05-04', '2026-05-05', '2026-05-06', '2026-05-11', '2026-05-12', '2026-05-13'] as $date) {
            $this->travelTo(Carbon::parse("{$date} 19:42:00"));
            $this->centerUser->refresh()->checkIn(CheckInMethod::BEACON);
        }

        $this->createCheckIn(Carbon::parse('2026-05-14 07:00:00'), Carbon::parse('2026-05-14 08:10:00'));
        $this->travelTo(Carbon::parse('2026-05-14 20:00:00'));

        $rows = $this->getCheckIns()->assertStatus(200)->json('data');

        $this->assertEquals([
            ['2026-05-14', 0, 0, null],
            ['2026-05-13', 30, 300, 2],
            ['2026-05-12', 10, 100, null],
        ], collect($rows)->take(3)->map(fn (array $row) => [$row['checked_in_on'], $row['reward_xp'], $row['reward_point'], $row['bonus_weeks']])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_달별_출석_기록을_조회할_수_있다()
    {
        $this->createCheckIn(Carbon::parse('2026-04-30 19:00:00'), Carbon::parse('2026-04-30 20:00:00'));
        $mayFirst = $this->createCheckIn(Carbon::parse('2026-05-01 07:00:00'), Carbon::parse('2026-05-01 08:00:00'));
        $mayEleventh = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));
        $mayLast = $this->createCheckIn(Carbon::parse('2026-05-31 10:00:00'), Carbon::parse('2026-05-31 11:00:00'));
        $this->createCheckIn(Carbon::parse('2026-06-01 10:00:00'));

        $response = $this->getCheckIns(['month' => '2026-05', 'per_page' => 31])
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 31);

        $this->assertEquals([$mayLast->id, $mayEleventh->id, $mayFirst->id], collect($response->json('data'))->pluck('id')->all());

        $this->getCheckIns(['month' => '2026-05'])->assertStatus(200)->assertJsonPath('meta.per_page', 10);
        $this->getCheckIns(['month' => '2026-5-1'])->assertStatus(422)->assertJsonValidationErrors('month');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_31일에도_30일까지인_달의_출석_기록을_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-05-31 20:00:00'));
        $april = $this->createCheckIn(Carbon::parse('2026-04-30 19:00:00'));
        $this->createCheckIn(Carbon::parse('2026-05-01 19:00:00'));

        $ids = collect($this->getCheckIns(['month' => '2026-04', 'per_page' => 31])->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$april->id], $ids);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_최근_출석을_최신순으로_조회할_수_있다()
    {
        $checkIns = collect([1, 3, 5, 7])->mapWithKeys(fn (int $days) => [$days => CheckIn::factory()->for($this->centerUser)->daysAgo($days)->create()]);
        $this->createCheckIn(Carbon::parse('2026-04-28 19:00:00'));

        $ids = collect($this->getCheckIns(['per_page' => 3])->assertStatus(200)->assertJsonCount(3, 'data')->json('data'))->pluck('id')->all();

        $this->assertEquals([$checkIns[1]->id, $checkIns[3]->id, $checkIns[5]->id], $ids);

        $todayCheckIn = $this->createCheckIn(today()->setTime(19, 0));
        $this->getCheckIns(['per_page' => 3])->assertStatus(200)->assertJsonPath('data.0.id', $todayCheckIn->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_최근_출석에서_그날_끝낸_운동의_부위와_운동_시간을_본다()
    {
        $today = $this->createCheckIn(today()->setTime(19, 0));
        $yesterday = $this->createCheckIn(today()->subDay()->setTime(19, 0), today()->subDay()->setTime(21, 0));
        $workout = fn (string $startedAt, ?string $endedAt, ?array $types, ?CenterUser $centerUser = null) => Workout::factory()->create([
            'routine_id' => null,
            'center_id' => $this->gangnam->id,
            'center_user_id' => ($centerUser ?? $this->centerUser)->id,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'types' => $types,
        ]);
        $workout('2026-05-14 19:24:00', '2026-05-14 19:48:12', [WorkoutType::CARDIO, WorkoutType::LOWER]);
        $workout('2026-05-14 19:50:00', '2026-05-14 20:00:00', [WorkoutType::LOWER, WorkoutType::CORE]);
        $workout('2026-05-14 20:00:00', null, null);
        $workout('2026-05-14 19:00:00', '2026-05-14 19:30:00', [WorkoutType::UPPER], CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]));

        $rows = collect($this->getCheckIns(['per_page' => 3])->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals([[WorkoutType::LOWER, WorkoutType::CARDIO, WorkoutType::CORE], 2052], [$rows[$today->id]['workout_types'], $rows[$today->id]['workout_seconds']]);
        $this->assertEquals([[], null, 120], [$rows[$yesterday->id]['workout_types'], $rows[$yesterday->id]['workout_seconds'], $rows[$yesterday->id]['duration_minutes']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터의_출석만_조회한다()
    {
        $mine = $this->createCheckIn(today()->subDay()->setTime(19, 0));

        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->createCheckIn(today()->subDays(2)->setTime(19, 0), null, $yeoksamCenterUser);
        $otherCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $this->createCheckIn(today()->subDay()->setTime(18, 0), null, $otherCenterUser);

        $this->assertEquals([$mine->id], collect($this->getCheckIns()->assertStatus(200)->json('data'))->pluck('id')->all());
        $this->assertEquals([$mine->id], collect($this->getCheckIns(['month' => '2026-05'])->assertStatus(200)->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고르지_않았으면_출석_기록을_조회할_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->getCheckIns()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_체크인_API를_쓸_수_없다()
    {
        $this->createAliveMembership();
        $this->actingAs($this->trainer);

        $this->getCheckIns()->assertStatus(401);
        $this->checkIn()->assertStatus(401);

        $this->assertNoCheckIn();

        $this->actingAs(Owner::factory()->create());
        $this->getCheckIns()->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_입장_날짜와_시각을_조회할_수_있다()
    {
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));

        $item = $this->getCheckIns()->assertStatus(200)->json('data.0');

        $this->assertEquals($checkIn->id, $item['id']);
        $this->assertEquals($this->centerUser->id, $item['center_user_id']);
        $this->assertEquals('2026-05-11', $item['checked_in_on']);
        $this->assertEquals('2026-05-11 19:42:00', $item['checked_in_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_퇴장_시각을_조회할_수_있다()
    {
        $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));
        $this->createCheckIn(today()->setTime(19, 0));

        $items = $this->getCheckIns()->assertStatus(200)->json('data');

        $this->assertNull($items[0]['checked_out_at']);
        $this->assertEquals('2026-05-11 21:08:00', $items[1]['checked_out_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_머문_시간을_조회할_수_있다()
    {
        $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));
        $this->createCheckIn(today()->setTime(19, 0));

        $items = $this->getCheckIns()->assertStatus(200)->json('data');

        $this->assertNull($items[0]['duration_minutes']);
        $this->assertEquals(86, $items[1]['duration_minutes']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_자동_퇴장한_출석은_머문_시간이_없다()
    {
        $checkIn = CheckIn::factory()->for($this->centerUser)->at(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-12 01:42:00'))->autoCheckedOut()->create();
        $this->createCheckIn(Carbon::parse('2026-05-10 19:42:00'), Carbon::parse('2026-05-10 21:08:00'));

        $items = $this->getCheckIns()->assertStatus(200)->json('data');

        $this->assertEquals([1, '2026-05-12 01:42:00', null], [$items[0]['is_auto_checked_out'], $items[0]['checked_out_at'], $items[0]['duration_minutes']]);
        $this->assertEquals([0, '2026-05-10 21:08:00', 86], [$items[1]['is_auto_checked_out'], $items[1]['checked_out_at'], $items[1]['duration_minutes']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_출석_목록을_조회할_수_있다()
    {
        $otherCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id]);
        $first = $this->createCheckIn(Carbon::parse('2026-05-01 07:00:00'));
        $second = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'));
        $third = $this->createCheckIn(Carbon::parse('2026-05-12 08:00:00'), null, $otherCenterUser);

        $this->actingAs($this->admin, 'admin');

        $response = $this->json('get', '/api/admin/check-ins')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 10);
        $this->assertEquals(StringUtils::maskContact($this->centerUser->contact), collect($response->json('data'))->firstWhere('id', $second->id)['center_user']['contact']);

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/check-ins', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$third->id], $idsOf(['center_id' => $this->yeoksam->id]));
        $this->assertEquals([$first->id], $idsOf(['center_user_id' => $this->centerUser->id, 'order_by' => 'checked_in_at', 'order_direction' => 'asc', 'per_page' => 1]));
        $this->assertEquals([$second->id, $third->id], $idsOf(['started_at' => '2026-05-11', 'ended_at' => '2026-05-12', 'order_by' => 'id', 'order_direction' => 'asc']));

        $this->json('get', '/api/admin/check-ins', ['order_by' => 'checked_in_on'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_출석_상세를_조회할_수_있다()
    {
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/check-ins/{$checkIn->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $checkIn->id)
            ->assertJsonPath('data.duration_minutes', 86)
            ->assertJsonPath('data.center_user.id', $this->centerUser->id)
            ->assertJsonPath('data.center_user.name', '이*훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_출석_시각을_수정할_수_있다()
    {
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'));

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/check-ins/{$checkIn->id}", [
                'checked_in_at' => '2026-05-10 18:00:00',
                'checked_out_at' => '2026-05-10 19:30:00',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.checked_in_on', '2026-05-10')
            ->assertJsonPath('data.duration_minutes', 90);

        $checkIn->refresh();
        $this->assertEquals('2026-05-10 18:00:00', $checkIn->checked_in_at);
        $this->assertEquals('2026-05-10 19:30:00', $checkIn->checked_out_at);
        $this->assertEquals('2026-05-10', $checkIn->checked_in_on);

        $this->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-10 18:00:00', 'checked_out_at' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.checked_out_at', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_자동_퇴장_시각을_그대로_두고_저장하면_자동_퇴장으로_남는다()
    {
        $checkIn = CheckIn::factory()->for($this->centerUser)->at(Carbon::parse('2026-05-11 19:42:30'), Carbon::parse('2026-05-12 01:42:30'))->autoCheckedOut()->create();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-11 19:40:00', 'checked_out_at' => '2026-05-12 01:42:00'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_auto_checked_out', 1)
            ->assertJsonPath('data.duration_minutes', null);

        $this->assertEquals(1, $checkIn->fresh()->is_auto_checked_out);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_자동_퇴장_시각을_고치거나_비우면_자동_퇴장이_아니다()
    {
        $checkIn = CheckIn::factory()->for($this->centerUser)->at(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-12 01:42:00'))->autoCheckedOut()->create();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-11 19:42:00', 'checked_out_at' => '2026-05-11 21:00:00'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_auto_checked_out', 0)
            ->assertJsonPath('data.duration_minutes', 78);
        $this->assertEquals(0, $checkIn->fresh()->is_auto_checked_out);

        $checkIn->update(['checked_out_at' => '2026-05-12 01:42:00', 'is_auto_checked_out' => 1]);

        $this->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-11 19:42:00', 'checked_out_at' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.checked_out_at', null)
            ->assertJsonPath('data.is_auto_checked_out', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_입장보다_이른_퇴장_시각으로_바꿀_수_없다()
    {
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));

        $response = $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/check-ins/{$checkIn->id}", [
                'checked_in_at' => '2026-05-11 19:42:00',
                'checked_out_at' => '2026-05-11 19:00:00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('checked_out_at');

        $this->assertStringContainsString('퇴장 시각', $response->json('errors.checked_out_at.0'));
        $this->assertStringContainsString('입장 시각', $response->json('errors.checked_out_at.0'));
        $this->assertEquals('2026-05-11 21:08:00', $checkIn->fresh()->checked_out_at);

        $this->json('patch', "/api/admin/check-ins/{$checkIn->id}", [
            'checked_in_at' => '2026-05-11 19:42:00',
            'checked_out_at' => '2026-05-11 19:42:00',
        ])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_같은_날_출석이_있는_날짜로_시각을_바꿀_수_없다()
    {
        $this->createCheckIn(Carbon::parse('2026-05-10 18:00:00'));
        $checkIn = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'), Carbon::parse('2026-05-11 21:08:00'));

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-10 20:00:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '그날 출석 기록이 이미 있습니다.');

        $checkIn->refresh();
        $this->assertEquals('2026-05-11 19:42:00', $checkIn->checked_in_at);
        $this->assertEquals('2026-05-11 21:08:00', $checkIn->checked_out_at);
        $this->assertEquals('2026-05-11', $checkIn->checked_in_on);

        $this->json('patch', "/api/admin/check-ins/{$checkIn->id}", ['checked_in_at' => '2026-05-11 19:00:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_출석을_일괄_삭제할_수_있다()
    {
        $first = $this->createCheckIn(Carbon::parse('2026-05-10 18:00:00'));
        $second = $this->createCheckIn(Carbon::parse('2026-05-11 19:42:00'));
        $kept = $this->createCheckIn(Carbon::parse('2026-05-12 19:42:00'));

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/check-ins', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        $this->assertDatabaseMissing('check_ins', ['id' => $first->id]);
        $this->assertDatabaseMissing('check_ins', ['id' => $second->id]);
        $this->assertDatabaseHas('check_ins', ['id' => $kept->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자_출석_API를_쓸_수_없다()
    {
        $checkIn = $this->createCheckIn(today()->setTime(19, 0));

        $this->json('get', '/api/admin/check-ins')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('delete', '/api/admin/check-ins', ['ids' => [$checkIn->id]])->assertStatus(401);

        $this->assertDatabaseHas('check_ins', ['id' => $checkIn->id]);
    }
}
