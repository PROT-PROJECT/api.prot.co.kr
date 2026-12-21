<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

class OwnerBeaconsTest extends BaseTestCase
{
    private const BEACON_UUID = 'FDA50693-A4E2-4FB1-AFCF-C6EB07647825';

    private const TAKEN_MESSAGE = '다른 헬스장이 쓰고 있는 비콘입니다. 비콘 설정 앱에서 UUID 나 Major 를 바꾼 뒤 다시 등록해주세요.';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);
    }

    private function register(mixed $beaconUuid, mixed $beaconMajor)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center/beacon', ['beacon_uuid' => $beaconUuid, 'beacon_major' => $beaconMajor]);
    }

    private function unregister()
    {
        return $this->actingAs($this->owner)->json('delete', '/api/owner/center/beacon');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터에_체크인_비콘을_등록하고_센터_정보에서_본다()
    {
        $this->actingAs($this->owner)->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', null)
            ->assertJsonPath('data.beacon_major', null);

        $this->register(Str::lower(self::BEACON_UUID), 10001)
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', self::BEACON_UUID)
            ->assertJsonPath('data.beacon_major', 10001);

        $this->actingAs($this->owner)->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', self::BEACON_UUID)
            ->assertJsonPath('data.beacon_major', 10001);

        $this->assertNull($this->yeoksam->fresh()->beacon_uuid);

        $member = User::factory()->create(['center_id' => $this->gangnam->id]);
        $this->actingAs($member)->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.beacon_uuid', self::BEACON_UUID)
            ->assertJsonPath('data.center.beacon_major', 10001);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_비콘을_바꾸거나_등록을_해제할_수_있다()
    {
        $this->register(self::BEACON_UUID, 1)->assertStatus(200);

        $this->register(self::BEACON_UUID, 2)->assertStatus(200)->assertJsonPath('data.beacon_major', 2);

        $this->unregister()
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', null)
            ->assertJsonPath('data.beacon_major', null);

        $gangnam = $this->gangnam->fresh();
        $this->assertNull($gangnam->beacon_uuid);
        $this->assertNull($gangnam->beacon_major);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터가_쓰는_비콘을_등록할_수_없다()
    {
        $otherCenter = Center::factory()->create(['owner_id' => Owner::factory()->create()->id, 'beacon_uuid' => self::BEACON_UUID, 'beacon_major' => 3]);

        $this->register(self::BEACON_UUID, 3)->assertStatus(403)->assertJsonPath('message', self::TAKEN_MESSAGE);
        $this->assertNull($this->gangnam->fresh()->beacon_uuid);

        $this->register(self::BEACON_UUID, 4)->assertStatus(200);

        $this->yeoksam->update(['beacon_uuid' => self::BEACON_UUID, 'beacon_major' => 5]);
        $this->register(self::BEACON_UUID, 5)->assertStatus(403)->assertJsonPath('message', self::TAKEN_MESSAGE);
        $this->assertEquals(4, $this->gangnam->fresh()->beacon_major);

        $otherCenter->update(['beacon_major' => null]);
        $this->register(self::BEACON_UUID, 6)->assertStatus(403)->assertJsonPath('message', self::TAKEN_MESSAGE);
        $this->assertEquals(4, $this->gangnam->fresh()->beacon_major);
        $this->register('C2A94B61-726C-4954-9C7C-EB12BC5B9F3E', 6)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_Major_를_비우거나_UUID_모양이_아닌_값으로_비콘을_등록할_수_없다()
    {
        $this->register(self::BEACON_UUID, null)
            ->assertStatus(422)
            ->assertJsonPath('errors.beacon_major.0', 'Major 값을 입력해주세요.');

        foreach ([-1, 65536, 'abc'] as $beaconMajor) {
            $this->register(self::BEACON_UUID, $beaconMajor)->assertStatus(422)->assertJsonValidationErrors('beacon_major');
        }

        foreach (['abc', 'FDA50693A4E24FB1AFCFC6EB07647825', 0, null] as $beaconUuid) {
            $this->register($beaconUuid, 1)->assertStatus(422)->assertJsonValidationErrors('beacon_uuid');
        }

        $this->assertNull($this->gangnam->fresh()->beacon_uuid);

        $this->register(self::BEACON_UUID, 65535)->assertStatus(200)->assertJsonPath('data.beacon_major', 65535);
        $this->register(self::BEACON_UUID, 0)->assertStatus(200)->assertJsonPath('data.beacon_major', 0);
    }
}
