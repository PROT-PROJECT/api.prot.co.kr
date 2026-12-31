<?php

namespace Tests\Feature;

use App\Enums\CheckInMethod;
use App\Enums\ConsentDocument;
use App\Enums\LocationUsageType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\LocationUsage;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

/*
 * 위치기반서비스 이용약관 동의와 위치정보 이용 사실 확인자료 (위치정보법 제16조 제2항).
 * 확인자료는 계정, 기능, 시각만 남기고 좌표는 남기지 않는다. 6개월이 지나면 지운다
 */
class LocationUsagesTest extends BaseTestCase
{
    private Center $center;

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));

        $this->center = Center::factory()->create();
        $this->trainer = Trainer::factory()->create();
    }

    private function location(): array
    {
        return ['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE, 'longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE];
    }

    // 센터 고르기의 내 주변보기. 기기에서 받은 사람의 위치다
    private function getNearbyCenters()
    {
        return $this->json('get', '/api/centers', [...$this->location(), 'is_device_location' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너는_위치기반서비스_이용약관에_동의할_수_있다()
    {
        foreach ([[$this->user, '/api/users/me'], [$this->trainer, '/api/trainer/trainers/me']] as [$account, $myInfoPath]) {
            $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
            $this->actingAs($account)->json('get', $myInfoPath)->assertStatus(200)->assertJsonPath('data.location_agreed_at', null);

            $this->json('post', "{$myInfoPath}/location-agreement")
                ->assertStatus(200)
                ->assertJsonPath('data.id', $account->id)
                ->assertJsonPath('data.location_agreed_at', '2027-01-05 10:00:00');

            // 다시 동의해도 처음 동의한 시각이 남는다
            $this->travel(1)->days();
            $this->json('post', "{$myInfoPath}/location-agreement")->assertStatus(200);
            $this->assertEquals('2027-01-05 10:00:00', $account->fresh()->location_agreed_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 동의를_철회하면_이용_사실과_비콘_값을_지우고_보낸_위치를_쓰지_않는다()
    {
        $centerUser = CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);
        $checkIn = CheckIn::query()->create(['center_id' => $this->center->id, 'center_user_id' => $centerUser->id, 'method' => CheckInMethod::BEACON, 'beacon_minor' => 1, 'beacon_rssi' => -60, 'checked_in_at' => '2027-01-04 09:00:00', 'checked_in_on' => '2027-01-04']);

        foreach ([[$this->user, '/api/users/me'], [$this->trainer, '/api/trainer/trainers/me']] as [$account, $myInfoPath]) {
            $this->actingAs($account)->json('post', "{$myInfoPath}/location-agreement")->assertStatus(200);
            $this->getNearbyCenters()->assertStatus(200);

            $this->json('delete', "{$myInfoPath}/location-agreement")
                ->assertStatus(200)
                ->assertJsonPath('data.location_agreed_at', null);
            // 다시 철회해도 그대로 성공이다
            $this->json('delete', "{$myInfoPath}/location-agreement")->assertStatus(200);

            $this->assertNull($account->fresh()->location_agreed_at);
            $this->assertNotNull($account->consentRecords()->where('document', ConsentDocument::LOCATION_TERMS)->sole()->withdrawn_at);
            $this->getNearbyCenters()->assertStatus(200)->assertJsonPath('data.0.distance', null);
            $this->assertSame(0, LocationUsage::query()->whereMorphedTo('account', $account)->count());
        }

        $this->assertNull($checkIn->fresh()->beacon_minor);
        $this->assertNull($checkIn->fresh()->beacon_rssi);
        $this->assertSame('2027-01-04 09:00:00', (string) $checkIn->fresh()->checked_in_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 철회는_본인_기록만_지우고_다른_계정의_기록은_남긴다()
    {
        $this->user->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        $other = User::factory()->create(['location_agreed_at' => '2027-01-01 10:00:00']);
        $myCheckIns = [
            $this->beaconCheckIn(['user_id' => $this->user->id]),
            // 지점 제공 동의를 철회해 연결이 끊긴 명부의 출석
            $this->beaconCheckIn(['user_id' => null, 'withdrawn_user_id' => $this->user->id, 'center_id' => Center::factory()->create()->id]),
        ];
        $otherCheckIn = $this->beaconCheckIn(['user_id' => $other->id]);
        // 번호가 같은 트레이너의 기록과 다른 회원의 기록
        foreach ([['user', $this->user->id], ['user', $other->id], ['trainer', $this->user->id]] as [$type, $id]) {
            LocationUsage::query()->forceCreate(['account_type' => $type, 'account_id' => $id, 'type' => LocationUsageType::NEARBY_CENTERS]);
        }

        $this->actingAs($this->user)->json('delete', '/api/users/me/location-agreement')->assertStatus(200);

        $this->assertEquals(
            [['user', $other->id], ['trainer', $this->user->id]],
            LocationUsage::query()->orderBy('id')->get()->map(fn (LocationUsage $usage) => [$usage->account_type, $usage->account_id])->all(),
        );
        foreach ($myCheckIns as $checkIn) {
            $this->assertNull($checkIn->fresh()->beacon_minor);
        }
        $this->assertEquals(1, $otherCheckIn->fresh()->beacon_minor);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 동의가_없으면_잠근_뒤에도_이용_사실과_비콘_값을_남기지_않는다()
    {
        $centerUser = CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);

        $this->actingAs($this->user);
        $this->assertFalse(LocationUsage::record(LocationUsageType::NEARBY_CENTERS, TestSeeder::GANGNAM_STATION_LATITUDE));
        $this->assertNull($centerUser->checkIn(CheckInMethod::BEACON, 1, -60));
        $this->assertSame(0, LocationUsage::query()->count() + CheckIn::query()->count());
    }

    private function beaconCheckIn(array $centerUser): CheckIn
    {
        $centerUser = CenterUser::factory()->create(['center_id' => $this->center->id, ...$centerUser]);

        return CheckIn::query()->create(['center_id' => $centerUser->center_id, 'center_user_id' => $centerUser->id, 'method' => CheckInMethod::BEACON, 'beacon_minor' => 1, 'beacon_rssi' => -60, 'checked_in_at' => '2027-01-04 09:00:00', 'checked_in_on' => '2027-01-04']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 위치를_보낸_회원과_트레이너의_이용_사실이_좌표_없이_남는다()
    {
        $this->user->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        $this->trainer->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);

        $this->getNearbyCenters()->assertStatus(200);
        $this->json('get', '/api/inquiries/centers', $this->location())->assertStatus(200);
        $this->actingAs($this->trainer)->getNearbyCenters()->assertStatus(200);

        $this->assertEquals([
            ['user', $this->user->id, LocationUsageType::NEARBY_CENTERS],
            ['user', $this->user->id, LocationUsageType::CENTER_DISTANCES],
            ['trainer', $this->trainer->id, LocationUsageType::NEARBY_CENTERS],
        ], LocationUsage::query()->orderBy('id')->get()->map(fn (LocationUsage $locationUsage) => [$locationUsage->account_type, $locationUsage->account_id, $locationUsage->type])->all());

        $this->assertEqualsCanonicalizing(['id', 'account_type', 'account_id', 'type', 'created_at', 'updated_at'], Schema::getColumnListing('location_usages'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 위치를_보내지_않았거나_센터_좌표를_보냈거나_로그인하지_않은_요청은_이용_사실을_남기지_않는다()
    {
        $this->user->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);

        $this->json('get', '/api/centers')->assertStatus(200);
        // 길찾기 지도의 주변 센터는 사람의 위치가 아니라 고른 센터의 좌표로 찾는다
        $this->json('get', '/api/centers', $this->location())->assertStatus(200);
        $this->json('get', '/api/inquiries/centers')->assertStatus(200);
        $this->forgetLogin()->getNearbyCenters()->assertStatus(200);

        $this->assertEquals(0, LocationUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_사실은_6개월이_지나면_지운다()
    {
        $this->user->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        $this->getNearbyCenters()->assertStatus(200);
        $expired = LocationUsage::query()->sole();

        $this->travelTo(Carbon::parse('2027-01-06 10:00:00'));
        $this->getNearbyCenters()->assertStatus(200);
        $kept = LocationUsage::query()->latest('id')->firstOrFail();

        $this->travelTo(Carbon::parse('2027-07-06 04:10:00'));
        $this->artisan('model:prune', ['--model' => [LocationUsage::class]])->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelExists($kept);

        $prune = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'model:prune') && Str::contains($event->command, 'LocationUsage'));
        $this->assertEquals('10 4 * * *', $prune->expression);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_사실은_말일에_지울_때도_6개월이_지나기_전에는_남긴다()
    {
        $this->user->update(['location_agreed_at' => '2027-01-01 10:00:00']);
        // 8월 31일의 6개월 전은 2월 28일이다. 없는 날짜(2월 31일)를 3월로 넘기면 3월 1일 기록이 먼저 지워진다
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        $this->getNearbyCenters()->assertStatus(200);

        $this->travelTo(Carbon::parse('2027-08-31 04:10:00'));
        $this->artisan('model:prune', ['--model' => [LocationUsage::class]])->assertSuccessful();

        $this->assertEquals(1, LocationUsage::query()->count());
    }
}
