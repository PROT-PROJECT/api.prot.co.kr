<?php

namespace Tests\Feature;

use App\Enums\LocationUsageType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\LocationUsage;
use App\Models\Trainer;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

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

            $this->travel(1)->days();
            $this->json('post', "{$myInfoPath}/location-agreement")->assertStatus(200);
            $this->assertEquals('2027-01-05 10:00:00', $account->fresh()->location_agreed_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 위치를_보낸_회원과_트레이너의_이용_사실이_좌표_없이_남는다()
    {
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
        CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);

        $this->json('get', '/api/centers')->assertStatus(200);
        $this->json('get', '/api/centers', $this->location())->assertStatus(200);
        $this->json('get', '/api/inquiries/centers')->assertStatus(200);
        $this->forgetLogin()->getNearbyCenters()->assertStatus(200);

        $this->assertEquals(0, LocationUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_사실은_6개월이_지나면_지운다()
    {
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
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        $this->getNearbyCenters()->assertStatus(200);

        $this->travelTo(Carbon::parse('2027-08-31 04:10:00'));
        $this->artisan('model:prune', ['--model' => [LocationUsage::class]])->assertSuccessful();

        $this->assertEquals(1, LocationUsage::query()->count());
    }
}
