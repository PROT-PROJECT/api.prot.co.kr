<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\CenterFacility;
use App\Models\Owner;
use App\Models\User;
use Database\Seeders\TestSeeder;
use Tests\BaseTestCase;

/*
 * 02 센터와 소속: 편의시설. 편의시설만 다루는 API 는 없고 저장은 CentersTest 의 PATCH /api/owner/center 에 있다
 */
class CenterFacilitiesTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);

        foreach (TestSeeder::GANGNAM_FACILITIES as $index => $name) {
            CenterFacility::factory()->create(['center_id' => $this->gangnam->id, 'name' => $name, 'order' => $index + 1]);
        }
    }

    private function getFacilities(Center $center): array
    {
        return $this->json('get', "/api/centers/{$center->id}")->assertStatus(200)->json('data.facilities');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_편의시설_이름을_조회할_수_있다()
    {
        $this->assertEquals(TestSeeder::GANGNAM_FACILITIES, collect($this->getFacilities($this->gangnam))->pluck('name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_편의시설을_순서대로_조회할_수_있다()
    {
        // 만든 순서(id)와 순서(order)가 다르게 둔다
        CenterFacility::query()->where('center_id', $this->gangnam->id)->where('name', 'PT룸')->update(['order' => 7]);

        $facilities = collect($this->getFacilities($this->gangnam));

        $this->assertEquals(['샤워실', '사우나', '주차', '락커', 'GX', 'PT룸'], $facilities->pluck('name')->all());
        $this->assertEquals([2, 3, 4, 5, 6, 7], $facilities->pluck('order')->all());
        $this->assertEquals(['id', 'name', 'order'], array_keys($facilities->first()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_다른_센터의_편의시설은_조회되지_않는다()
    {
        $this->assertEquals([], $this->getFacilities($this->yeoksam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 팩토리는_한_실행에서_편의시설을_몇_개를_만들어도_이름이_겹치지_않는다()
    {
        // 이름 후보 8개에서 faker unique 로 고르던 때는 9번째에 OverflowException 이 났다
        $facilities = CenterFacility::factory()->count(12)->create(['center_id' => $this->yeoksam->id]);

        $this->assertCount(12, $facilities->pluck('name')->unique());
        $this->assertTrue($facilities->every(fn (CenterFacility $facility) => mb_strlen($facility->name) <= 20));
    }
}
