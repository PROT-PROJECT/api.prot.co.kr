<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\Owner;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

/*
 * 대표 웹 설정의 체크인 비콘 등록, 변경, 해제 (사용자 지시 12-11, 정해야할것 04-G).
 * 대표는 비콘 설정 앱에 나오는 UUID 와 Major 를 지금 센터에 등록한다. 관리자 센터 수정과 달리 Major 를 비울 수 없다.
 * 비콘을 등록한 센터가 체크인 QR 입장을 받지 않는 것은 CheckInsTest 가 본다
 */
class OwnerBeaconsTest extends BaseTestCase
{
    // 비콘 UUID (테스트 값. 저장은 대문자다)
    private const BEACON_UUID = 'FDA50693-A4E2-4FB1-AFCF-C6EB07647825';

    private const TAKEN_MESSAGE = '다른 헬스장이 쓰고 있는 비콘입니다. 비콘 설정 앱에서 UUID 나 Major 를 바꾼 뒤 다시 등록해주세요.';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        // 박지훈 대표는 강남점, 역삼점을 갖고 지금 센터는 강남점이다. 두 지점 모두 비콘이 없다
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

        // 소문자로 넣어도 대문자로 저장한다
        $this->register(Str::lower(self::BEACON_UUID), 10001)
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', self::BEACON_UUID)
            ->assertJsonPath('data.beacon_major', 10001);

        $this->actingAs($this->owner)->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', self::BEACON_UUID)
            ->assertJsonPath('data.beacon_major', 10001);

        // 다른 지점에는 등록되지 않는다
        $this->assertNull($this->yeoksam->fresh()->beacon_uuid);

        // 이 센터 회원앱은 내 정보로 받은 비콘을 감지한다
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

        // 지금 센터 비콘과는 겹치지 않아 Major 만 바꿀 수 있다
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

        // 같은 UUID 라도 Major 가 다르면 된다
        $this->register(self::BEACON_UUID, 4)->assertStatus(200);

        // 내 다른 지점의 비콘과도 겹치면 안 된다
        $this->yeoksam->update(['beacon_uuid' => self::BEACON_UUID, 'beacon_major' => 5]);
        $this->register(self::BEACON_UUID, 5)->assertStatus(403)->assertJsonPath('message', self::TAKEN_MESSAGE);
        $this->assertEquals(4, $this->gangnam->fresh()->beacon_major);

        // 관리자가 Major 를 비워둔 센터는 그 UUID 비콘을 모두 받아서 어느 Major 로도 겹친다. 그때는 UUID 를 바꾸면 된다
        $otherCenter->update(['beacon_major' => null]);
        $this->register(self::BEACON_UUID, 6)->assertStatus(403)->assertJsonPath('message', self::TAKEN_MESSAGE);
        $this->assertEquals(4, $this->gangnam->fresh()->beacon_major);
        $this->register('C2A94B61-726C-4954-9C7C-EB12BC5B9F3E', 6)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_Major_를_비우거나_UUID_모양이_아닌_값으로_비콘을_등록할_수_없다()
    {
        // Major 를 비우면 그 UUID 비콘을 모두 받아 같은 UUID 를 쓰는 다른 센터가 등록할 수 없게 되므로 대표는 꼭 넣는다. 칸 이름은 비콘 설정 앱과 같은 Major 다
        $this->register(self::BEACON_UUID, null)
            ->assertStatus(422)
            ->assertJsonPath('errors.beacon_major.0', 'Major 값을 입력해주세요.');

        foreach ([-1, 65536, 'abc'] as $beaconMajor) {
            $this->register(self::BEACON_UUID, $beaconMajor)->assertStatus(422)->assertJsonValidationErrors('beacon_major');
        }

        // 하이픈이 없거나 숫자로 보낸 UUID 는 받지 않는다
        foreach (['abc', 'FDA50693A4E24FB1AFCFC6EB07647825', 0, null] as $beaconUuid) {
            $this->register($beaconUuid, 1)->assertStatus(422)->assertJsonValidationErrors('beacon_uuid');
        }

        $this->assertNull($this->gangnam->fresh()->beacon_uuid);

        // Major 는 0 부터 65535 까지 받는다
        $this->register(self::BEACON_UUID, 65535)->assertStatus(200)->assertJsonPath('data.beacon_major', 65535);
        $this->register(self::BEACON_UUID, 0)->assertStatus(200)->assertJsonPath('data.beacon_major', 0);
    }
}
