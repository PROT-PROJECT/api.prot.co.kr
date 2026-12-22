<?php

namespace Tests\Feature;

use App\Enums\CenterHourType;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterFacility;
use App\Models\CenterHour;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Holiday;
use App\Models\MembershipProduct;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Http\UploadedFile;
use Tests\BaseTestCase;

/*
 * 02 센터와 소속: 센터 목록과 자세히보기(누구나), 대표 지점 목록과 고르기, 대표 지금 센터 정보와 저장, 관리자 센터 API
 */
class CentersTest extends BaseTestCase
{
    // 강남점, 역삼점 비콘 UUID (테스트 값). 같은 UUID 에 비콘 번호 1, 2 로 센터를 나눈다
    const BEACON_UUID = 'E2C56DB5-DFFB-48D2-B060-D0F5A71096E0';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Center $bodyfit;

    private Center $coregym;

    private Center $ptStudio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);

        $this->gangnam = Center::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => '스트롱핏 강남점',
            'code' => 'KS482',
            'business_number' => '1234567890',
            'contact' => '02-1234-5678',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'introduction' => '강남역 3번 출구 도보 2분.',
            'beacon_uuid' => self::BEACON_UUID,
            'beacon_major' => 1,
            'latitude' => TestSeeder::GANGNAM_STATION_LATITUDE,
            'longitude' => TestSeeder::NEARBY_CENTER_LONGITUDES['스트롱핏 강남점'],
        ]);

        // 좌표가 없는 지점
        $this->yeoksam = Center::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => '스트롱핏 역삼점',
            'code' => 'YS728',
            'beacon_uuid' => self::BEACON_UUID,
            'beacon_major' => 2,
        ]);

        $this->owner->update(['center_id' => $this->gangnam->id]);

        // 다른 대표의 센터들
        $this->seolleung = $this->createOtherOwnerCenter('짐무드 선릉점');
        $this->bodyfit = $this->createOtherOwnerCenter('바디핏 역삼', TestSeeder::NEARBY_CENTER_LONGITUDES['바디핏 역삼']);
        $this->coregym = $this->createOtherOwnerCenter('코어짐 선릉', TestSeeder::NEARBY_CENTER_LONGITUDES['코어짐 선릉']);
        $this->ptStudio = $this->createOtherOwnerCenter('PT스튜디오 25', TestSeeder::NEARBY_CENTER_LONGITUDES['PT스튜디오 25']);
    }

    private function createOtherOwnerCenter(string $name, ?float $longitude = null): Center
    {
        $owner = Owner::factory()->create();

        $center = Center::factory()->create([
            'owner_id' => $owner->id,
            'name' => $name,
            'latitude' => $longitude === null ? null : TestSeeder::GANGNAM_STATION_LATITUDE,
            'longitude' => $longitude,
        ]);

        $owner->update(['center_id' => $center->id]);

        return $center;
    }

    private function getCenters(array $query = [])
    {
        return $this->json('get', '/api/centers', $query);
    }

    private function getCenter(Center $center, array $query = [])
    {
        return $this->json('get', "/api/centers/{$center->id}", $query);
    }

    private function stationLocation(): array
    {
        return ['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE, 'longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE];
    }

    private function centerForm(array $overrides = []): array
    {
        return [
            'name' => '스트롱핏 강남 본점',
            'contact' => '0298765432',
            'address' => '서울 강남구 테헤란로 456, 3층',
            'latitude' => 37.5,
            'longitude' => 127.03,
            'introduction' => '새로 고친 소개',
            'facilities' => ['PT룸', '샤워실'],
            ...$overrides,
        ];
    }

    private function updateCenter(array $form)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center', $form);
    }

    private function addFacilities(Center $center, array $names): void
    {
        foreach ($names as $index => $name) {
            CenterFacility::factory()->create(['center_id' => $center->id, 'name' => $name, 'order' => $index + 1]);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 누구나 센터 목록, 자세히보기
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_센터_목록을_조회할_수_있다()
    {
        $this->logout();

        $response = $this->getCenters()->assertStatus(200);

        // 위치가 없으면 이름순
        $this->assertEquals(
            ['PT스튜디오 25', '바디핏 역삼', '스트롱핏 강남점', '스트롱핏 역삼점', '짐무드 선릉점', '코어짐 선릉'],
            collect($response->json('data'))->pluck('name')->all()
        );
        $response->assertJsonPath('meta.per_page', 10);

        // 목록 카드의 영업시간 줄과 휴무 요일 문구가 쓴다
        $first = $response->json('data.0');
        $this->assertCount(8, $first['hours']);
        $this->assertEquals(CenterHourType::OPERATION, $first['today_hour']['type']);

        $this->getCenters(['per_page' => 2])
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_센터_이름으로_검색할_수_있다()
    {
        $items = $this->getCenters(['word' => '스트롱'])->assertStatus(200)->json('data');

        $this->assertEquals(['스트롱핏 강남점', '스트롱핏 역삼점'], collect($items)->pluck('name')->all());

        // 검색칸 placeholder 가 헬스장 이름이라 주소는 찾지 않는다
        $this->getCenters(['word' => '테헤란로'])->assertStatus(200)->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_가까운_센터부터_조회할_수_있다()
    {
        $items = $this->getCenters($this->stationLocation())->assertStatus(200)->json('data');

        $this->assertEquals(
            ['스트롱핏 강남점', '바디핏 역삼', '코어짐 선릉', 'PT스튜디오 25'],
            collect($items)->take(4)->pluck('name')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_좌표가_없는_센터는_목록_뒤에서_거리_없이_조회한다()
    {
        $items = collect($this->getCenters($this->stationLocation())->assertStatus(200)->json('data'));

        // 좌표가 없는 센터끼리는 이름순
        $this->assertEquals(['스트롱핏 역삼점', '짐무드 선릉점'], $items->slice(4)->pluck('name')->values()->all());
        $this->assertEquals([null, null], $items->slice(4)->pluck('distance')->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_위치를_반만_보내면_조회할_수_없다()
    {
        $this->getCenters(['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE])
            ->assertStatus(422)
            ->assertJsonValidationErrors('longitude');

        $this->getCenters(['longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE])
            ->assertStatus(422)
            ->assertJsonValidationErrors('latitude');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_지워진_센터는_목록에서_볼_수_없다()
    {
        $this->coregym->delete();

        $names = collect($this->getCenters()->assertStatus(200)->json('data'))->pluck('name');

        $this->assertCount(5, $names);
        $this->assertNotContains('코어짐 선릉', $names);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_센터_자세히보기를_조회할_수_있다()
    {
        $this->logout();
        $this->addFacilities($this->gangnam, ['PT룸', '샤워실']);
        MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 1개월']);

        $this->getCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnam->id)
            ->assertJsonCount(8, 'data.hours')
            ->assertJsonCount(8, 'data.consultation_hours')
            ->assertJsonCount(2, 'data.facilities')
            ->assertJsonCount(1, 'data.membership_products')
            ->assertJsonPath('data.today_hour.type', CenterHourType::OPERATION);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_지워진_센터의_자세히보기는_조회할_수_없다()
    {
        $this->coregym->delete();

        $this->getCenter($this->coregym)->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_센터_이름을_조회할_수_있다()
    {
        $this->getCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표_전화를_조회할_수_있다()
    {
        // 하이픈을 넣어 저장해도 숫자만 남는다. 하이픈은 프론트가 붙인다
        $this->getCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.contact', '0212345678');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_주소와_좌표를_조회할_수_있다()
    {
        $data = $this->getCenter($this->gangnam)->assertStatus(200)->json('data');

        $this->assertEquals('서울 강남구 테헤란로 123, 5층', $data['address']);
        $this->assertEquals(TestSeeder::GANGNAM_STATION_LATITUDE, (float) $data['latitude']);
        $this->assertEquals(TestSeeder::NEARBY_CENTER_LONGITUDES['스트롱핏 강남점'], (float) $data['longitude']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_헬스장_소개를_조회할_수_있다()
    {
        $this->getCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.introduction', '강남역 3번 출구 도보 2분.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_로고를_조회할_수_있다()
    {
        $this->gangnam->logoImg()->syncMedia(UploadedFile::fake()->image('logo.jpg'));

        $logo = $this->getCenter($this->gangnam)->assertStatus(200)->json('data.logo_img');

        $this->assertEquals(['id', 'name', 'url'], array_keys($logo));
        $this->assertEquals('logo.jpg', $logo['name']);

        $this->getCenter($this->yeoksam)->assertStatus(200)->assertJsonPath('data.logo_img', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_사진을_조회할_수_있다()
    {
        $this->gangnam->photoImgs()->syncMedia([UploadedFile::fake()->image('photo1.jpg'), UploadedFile::fake()->image('photo2.jpg')]);

        $photos = $this->getCenter($this->gangnam)->assertStatus(200)->json('data.photo_imgs');

        // 자세히보기 사진 수 글자(사진 1 / 12)는 배열 길이다
        $this->assertCount(2, $photos);
        $this->assertEquals(['id', 'name', 'url'], array_keys($photos[0]));

        $this->getCenter($this->yeoksam)->assertStatus(200)->assertJsonPath('data.photo_imgs', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_거리를_조회할_수_있다()
    {
        $this->getCenter($this->gangnam, $this->stationLocation())->assertStatus(200)->assertJsonPath('data.distance', 0.4);
        $this->getCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.distance', null);

        $distances = collect($this->getCenters($this->stationLocation())->json('data'))->take(4)->pluck('distance')->all();
        $this->assertEquals([0.4, 1.1, 1.8, 2.3], $distances);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_오늘_운영_시간을_조회할_수_있다()
    {
        // 수요일
        $this->travelTo(Carbon::parse('2026-11-18 10:00:00'));

        $wednesdayHour = $this->gangnam->operationHours()->where('day', Weekday::WED)->firstOrFail();

        $this->getCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.today_hour.id', $wednesdayHour->id)
            ->assertJsonPath('data.today_hour.type', CenterHourType::OPERATION)
            ->assertJsonPath('data.today_hour.day', Weekday::WED);

        $item = collect($this->getCenters()->json('data'))->firstWhere('id', $this->gangnam->id);
        $this->assertEquals($wednesdayHour->id, $item['today_hour']['id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_공휴일에는_오늘_운영_시간으로_공휴일_줄을_조회한다()
    {
        Holiday::factory()->create(['date' => today()->toDateString(), 'name' => '테스트 공휴일']);

        $holidayHour = $this->gangnam->operationHours()->where('day', Weekday::HOLIDAY)->firstOrFail();

        $this->getCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.today_hour.id', $holidayHour->id)
            ->assertJsonPath('data.today_hour.day', Weekday::HOLIDAY);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_요일별_운영_시간과_상담_시간을_조회할_수_있다()
    {
        // 줄을 거꾸로 다시 넣어 id 순서가 요일 순서와 다르게 한다
        $this->gangnam->hours()->delete();
        foreach (CenterHourType::getValues() as $type) {
            foreach (array_reverse(CenterHour::DEFAULT_HOURS) as $hour) {
                $this->gangnam->hours()->create([...$hour, 'type' => $type]);
            }
        }

        $data = $this->getCenter($this->gangnam)->assertStatus(200)->json('data');

        $this->assertEquals(Weekday::getValues(), collect($data['hours'])->pluck('day')->all());
        $this->assertEquals([CenterHourType::OPERATION], collect($data['hours'])->pluck('type')->unique()->values()->all());
        $this->assertEquals(Weekday::getValues(), collect($data['consultation_hours'])->pluck('day')->all());
        $this->assertEquals([CenterHourType::CONSULTATION], collect($data['consultation_hours'])->pluck('type')->unique()->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_노출한_회원권_상품만_조회할_수_있다()
    {
        // 만든 순서와 노출 순서(order)가 다르게 둔다
        MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 6개월', 'order' => 3]);
        MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 1개월', 'order' => 1]);
        MembershipProduct::factory()->hidden()->create(['center_id' => $this->gangnam->id, 'name' => '정기 12개월', 'order' => 4]);
        MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 3개월', 'order' => 2]);
        MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 정기 1개월']);

        $products = $this->getCenter($this->gangnam)->assertStatus(200)->json('data.membership_products');

        $this->assertEquals(['정기 1개월', '정기 3개월', '정기 6개월'], collect($products)->pluck('name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_센터_가입_코드는_조회할_수_없다()
    {
        $trainer = Trainer::factory()->create();

        foreach ([null, $trainer] as $account) {
            $account ? $this->actingAs($account) : $this->logout();

            foreach ($this->getCenters()->assertStatus(200)->json('data') as $item) {
                $this->assertArrayNotHasKey('code', $item);
                $this->assertArrayNotHasKey('business_number', $item);
            }

            $detail = $this->getCenter($this->gangnam)->assertStatus(200)->json('data');
            $this->assertArrayNotHasKey('code', $detail);
            $this->assertArrayNotHasKey('business_number', $detail);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_센터_비콘_번호는_조회할_수_없다()
    {
        foreach ([null, Trainer::factory()->create(['center_id' => $this->gangnam->id])] as $account) {
            $account ? $this->actingAs($account) : $this->logout();

            foreach ($this->getCenters()->assertStatus(200)->json('data') as $item) {
                $this->assertArrayNotHasKey('beacon_major', $item);
                $this->assertArrayNotHasKey('beacon_uuid', $item);
            }

            $gangnamData = $this->getCenter($this->gangnam)->assertStatus(200)->json('data');
            $this->assertArrayNotHasKey('beacon_major', $gangnamData);
            $this->assertArrayNotHasKey('beacon_uuid', $gangnamData);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터의_비콘_번호만_조회할_수_있다()
    {
        // 회원앱이 지금 센터 비콘을 감지할 때 쓴다 (00 Center RESOURCE)
        $user = User::factory()->create(['center_id' => $this->gangnam->id]);
        $this->actingAs($user);

        $items = collect($this->getCenters()->assertStatus(200)->json('data'));
        $this->assertEquals(1, $items->firstWhere('id', $this->gangnam->id)['beacon_major']);
        $this->assertArrayNotHasKey('beacon_major', $items->firstWhere('id', $this->yeoksam->id));

        $this->getCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.beacon_major', 1);
        $this->assertArrayNotHasKey('beacon_major', $this->getCenter($this->yeoksam)->assertStatus(200)->json('data'));
        $this->json('get', '/api/users/me')->assertStatus(200)->assertJsonPath('data.center.beacon_major', 1);

        // 비콘 UUID 도 지금 센터에만 준다
        $this->json('get', '/api/users/me')->assertStatus(200)->assertJsonPath('data.center.beacon_uuid', self::BEACON_UUID);
        $this->assertArrayNotHasKey('beacon_uuid', $this->getCenter($this->yeoksam)->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_한_번에_100개보다_많이_조회할_수_없다()
    {
        $this->getCenters(['per_page' => 101])->assertStatus(422)->assertJsonValidationErrors('per_page');
        $this->getCenters(['per_page' => 100])->assertStatus(200);
    }

    // ─────────────────────────────────────────────────────────────
    // 대표 지점 목록, 고르기, 지금 센터 정보
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_가진_지점_목록을_조회할_수_있다()
    {
        $response = $this->actingAs($this->owner)->json('get', '/api/owner/centers')->assertStatus(200);

        // 가입한 첫 지점이 위이고 페이지가 없다
        $this->assertEquals([$this->gangnam->id, $this->yeoksam->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonMissingPath('meta')
            ->assertJsonPath('data.0.code', 'KS482')
            ->assertJsonPath('data.1.code', 'YS728');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_대표의_지점을_목록에서_볼_수_없다()
    {
        $ids = collect($this->actingAs($this->owner)->json('get', '/api/owner/centers')->assertStatus(200)->json('data'))->pluck('id');

        $this->assertNotContains($this->seolleung->id, $ids);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_가진_지점으로_지금_센터를_바꿀_수_있다()
    {
        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/centers/{$this->yeoksam->id}/select")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->owner->id)
            ->assertJsonPath('data.center_id', $this->yeoksam->id)
            ->assertJsonPath('data.center.id', $this->yeoksam->id);

        $this->assertEquals($this->yeoksam->id, $this->owner->fresh()->center_id);

        $this->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.id', $this->yeoksam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_대표의_센터로_지금_센터를_바꿀_수_없다()
    {
        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/centers/{$this->seolleung->id}/select")
            ->assertStatus(403)
            ->assertJsonPath('message', '내 헬스장만 선택할 수 있습니다.');

        $this->assertEquals($this->gangnam->id, $this->owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_정보를_조회할_수_있다()
    {
        $this->addFacilities($this->gangnam, ['PT룸', '샤워실']);

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnam->id)
            ->assertJsonCount(2, 'data.facilities')
            ->assertJsonPath('data.users_count', 0)
            ->assertJsonPath('data.trainers_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터가_없으면_센터_정보를_조회할_수_없다()
    {
        $this->owner->update(['center_id' => null]);

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/center')
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->json('patch', '/api/owner/center', $this->centerForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터가_지워졌으면_센터_정보를_조회할_수_없다()
    {
        // 지금 센터 관계(center)는 지운 센터도 돌려주지만 대표 API 는 지운 센터로 일하지 않는다
        $this->gangnam->delete();

        $this->actingAs($this->owner)
            ->json('get', '/api/owner/center')
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_헬스장_가입_코드와_사업자_등록번호를_조회할_수_있다()
    {
        $this->actingAs($this->owner)
            ->json('get', '/api/owner/center')
            ->assertStatus(200)
            ->assertJsonPath('data.code', 'KS482')
            ->assertJsonPath('data.business_number', '1234567890');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원_수를_조회할_수_있다()
    {
        CenterUser::factory()->count(2)->create(['center_id' => $this->gangnam->id]);
        // 앱과 이어지지 않은 행도 센다
        CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        CenterUser::factory()->create(['center_id' => $this->gangnam->id])->delete();
        CenterUser::factory()->create(['center_id' => $this->yeoksam->id]);

        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.users_count', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너_수를_조회할_수_있다()
    {
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->onLeave()->create(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->resigned()->create(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->create(['center_id' => $this->yeoksam->id]);

        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.trainers_count', 3);
    }

    // ─────────────────────────────────────────────────────────────
    // 대표 헬스장 정보 저장
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_헬스장_정보를_수정할_수_있다()
    {
        $this->updateCenter($this->centerForm())
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnam->id)
            ->assertJsonPath('data.name', '스트롱핏 강남 본점')
            ->assertJsonCount(2, 'data.facilities');

        $center = $this->gangnam->fresh();
        $this->assertEquals('스트롱핏 강남 본점', $center->name);
        $this->assertEquals('0298765432', $center->contact);
        $this->assertEquals('서울 강남구 테헤란로 456, 3층', $center->address);
        $this->assertEquals('새로 고친 소개', $center->introduction);
        $this->assertEquals(37.5, (float) $center->latitude);
        $this->assertEquals(127.03, (float) $center->longitude);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_하이픈을_넣은_대표_전화를_숫자만_저장한다()
    {
        foreach (['02-1234-5678' => '0212345678', '1588-1234' => '15881234', '010-1234-5678' => '01012345678'] as $contact => $expected) {
            $this->updateCenter($this->centerForm(['contact' => $contact]))->assertStatus(200)->assertJsonPath('data.contact', $expected);
        }

        $this->updateCenter($this->centerForm(['contact' => null]))->assertStatus(200)->assertJsonPath('data.contact', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_숫자가_아닌_대표_전화를_저장할_수_없다()
    {
        // 숫자를 빼고 나면 빈 글자가 저장되던 값들이다
        foreach (['abc', '-', '02--1234-5678', '-0212345678', '021234567890'] as $contact) {
            $this->updateCenter($this->centerForm(['contact' => $contact]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('contact');
        }

        $this->assertEquals('0212345678', $this->gangnam->fresh()->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_편의시설을_더하고_빼고_순서를_바꿀_수_있다()
    {
        $this->addFacilities($this->gangnam, TestSeeder::GANGNAM_FACILITIES);

        $this->updateCenter($this->centerForm(['facilities' => ['샤워실', 'PT룸', '수건 제공']]))
            ->assertStatus(200)
            ->assertJsonPath('data.facilities.0.name', '샤워실')
            ->assertJsonPath('data.facilities.2.name', '수건 제공');

        // 보낸 목록 그대로 다시 만든다. 사우나, 주차, 락커, GX 는 없어지고 순서는 1부터다
        $facilities = CenterFacility::query()->where('center_id', $this->gangnam->id)->ordered()->get();

        $this->assertEquals(['샤워실', 'PT룸', '수건 제공'], $facilities->pluck('name')->all());
        $this->assertEquals([1, 2, 3], $facilities->pluck('order')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_편의시설_이름의_대소문자만_바꿔도_저장된다()
    {
        // MySQL(utf8mb4_unicode_ci)은 gx 와 GX 를 같은 값으로 봐서 이름으로 찾아 고치면 바뀌지 않는다. SQLite 는 대소문자를 가려 여기서는 재현되지 않는다
        $this->addFacilities($this->gangnam, ['gx', 'PT룸']);

        $this->updateCenter($this->centerForm(['facilities' => ['GX', 'PT룸']]))->assertStatus(200);

        $this->assertEquals(['GX', 'PT룸'], CenterFacility::query()->where('center_id', $this->gangnam->id)->ordered()->pluck('name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_편의시설을_보내지_않으면_모두_지워진다()
    {
        $this->addFacilities($this->gangnam, TestSeeder::GANGNAM_FACILITIES);

        // FormData 는 빈 배열을 보내지 못해 빠진 요청을 빈 목록으로 본다
        $form = $this->centerForm();
        unset($form['facilities']);

        $this->updateCenter($form)->assertStatus(200)->assertJsonPath('data.facilities', []);

        $this->assertEquals(0, CenterFacility::query()->where('center_id', $this->gangnam->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_같은_이름의_편의시설을_두_번_넣을_수_없다()
    {
        $this->updateCenter($this->centerForm(['facilities' => ['샤워실', 'PT룸', '샤워실']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facilities.2');

        // MySQL 은 대소문자를 가리지 않아 unique 에 걸리므로 대소문자만 다른 이름도 막는다
        $this->updateCenter($this->centerForm(['facilities' => ['GX', 'gx']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facilities.1');

        $this->assertEquals('스트롱핏 강남점', $this->gangnam->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_편의시설_이름을_20자보다_길게_쓸_수_없다()
    {
        $this->updateCenter($this->centerForm(['facilities' => [str_repeat('가', 21)]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facilities.0');

        $this->updateCenter($this->centerForm(['facilities' => [str_repeat('가', 20)]]))->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_로고와_사진을_올리고_남길_사진만_보내서_뺄_수_있다()
    {
        $data = $this->updateCenter($this->centerForm([
            'logo_img' => UploadedFile::fake()->image('logo.jpg'),
            'photo_imgs' => [UploadedFile::fake()->image('photo1.jpg'), UploadedFile::fake()->image('photo2.jpg')],
        ]))->assertStatus(200)->json('data');

        $this->assertEquals('logo.jpg', $data['logo_img']['name']);
        $this->assertCount(2, $data['photo_imgs']);

        // 받은 {id, name, url} 을 그대로 돌려보내도 된다
        $keptPhoto = $data['photo_imgs'][0];

        $data = $this->updateCenter($this->centerForm([
            'logo_img' => $data['logo_img'],
            'photo_imgs' => [$keptPhoto],
        ]))->assertStatus(200)->json('data');

        $this->assertEquals('logo.jpg', $data['logo_img']['name']);
        $this->assertEquals([$keptPhoto['id']], collect($data['photo_imgs'])->pluck('id')->all());
        $this->assertCount(1, $this->gangnam->fresh()->getMedia('photo_imgs'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미지_편집_결과를_올리고_같은_이름의_사진_중_하나만_남길_수_있다()
    {
        // 이미지 편집 모달은 Blob 을 보내 파일 이름에 확장자가 없고, 저장하면 모두 blob.png 가 된다
        $makeBlobImage = fn () => UploadedFile::fake()->createWithContent('blob', UploadedFile::fake()->image('edited.png')->get())->mimeType('image/png');

        $data = $this->updateCenter($this->centerForm([
            'logo_img' => $makeBlobImage(),
            'photo_imgs' => [$makeBlobImage(), $makeBlobImage()],
        ]))->assertStatus(200)->json('data');

        $this->assertEquals('blob.png', $data['logo_img']['name']);
        $this->assertEquals(['blob.png', 'blob.png'], collect($data['photo_imgs'])->pluck('name')->all());

        $keptPhoto = $data['photo_imgs'][1];

        $data = $this->updateCenter($this->centerForm([
            'logo_img' => $data['logo_img'],
            'photo_imgs' => [$keptPhoto],
        ]))->assertStatus(200)->json('data');

        $this->assertEquals([$keptPhoto['id']], collect($data['photo_imgs'])->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미지가_아닌_파일을_로고와_사진으로_올릴_수_없다()
    {
        $this->updateCenter($this->centerForm(['logo_img' => UploadedFile::fake()->create('logo.html', 10, 'text/html')]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('logo_img');

        $this->updateCenter($this->centerForm(['photo_imgs' => [UploadedFile::fake()->create('photo.php', 10, 'application/x-php')]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo_imgs.0');

        $this->assertCount(0, $this->gangnam->fresh()->getMedia('logo_img'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이름의_가운데에_막힌_확장자_조각이_있는_사진도_올릴_수_있다()
    {
        // 검증은 마지막 확장자(jpg, png)를 본다. 저장 이름을 무작위로 지어 Spatie 의 이름 검사(첫 점 뒤 pl, cgi 등 조각)에 걸려 500 이 나지 않는다 (UseMedia)
        $data = $this->updateCenter($this->centerForm([
            'logo_img' => UploadedFile::fake()->image('IMG.cgi.jpg'),
            'photo_imgs' => [UploadedFile::fake()->image('gym.pl.png')],
        ]))->assertStatus(200)->json('data');

        $this->assertEquals(['IMG.cgi.jpg', ['gym.pl.png']], [$data['logo_img']['name'], collect($data['photo_imgs'])->pluck('name')->all()]);
        $this->assertStringNotContainsString('IMG.cgi', $data['logo_img']['url']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_마지막_확장자가_막힌_확장자인_사진을_올릴_수_없다()
    {
        $imageContent = UploadedFile::fake()->image('photo.jpg')->get();

        foreach (['shell.pl', 'shell.cgi', 'photo.jpg.php5', '.htaccess'] as $name) {
            $this->updateCenter($this->centerForm(['photo_imgs' => [UploadedFile::fake()->createWithContent($name, $imageContent)]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('photo_imgs.0');
        }

        $this->assertCount(0, $this->gangnam->fresh()->getMedia('photo_imgs'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_가입_코드와_사업자_등록번호를_고칠_수_없다()
    {
        $this->updateCenter($this->centerForm(['code' => 'ZZZZZ', 'business_number' => '9999999999']))->assertStatus(200);

        $center = $this->gangnam->fresh();
        $this->assertEquals('KS482', $center->code);
        $this->assertEquals('1234567890', $center->business_number);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_정보를_고쳐도_다른_지점은_그대로다()
    {
        $this->addFacilities($this->yeoksam, ['수건 제공']);
        $this->yeoksam->photoImgs()->syncMedia([UploadedFile::fake()->image('yeoksam.jpg')]);

        // 요청의 center_id 는 받지 않고 지금 센터(강남점)만 고친다
        $this->updateCenter($this->centerForm(['facilities' => [], 'center_id' => $this->yeoksam->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->gangnam->id);

        $this->assertEquals('스트롱핏 강남 본점', $this->gangnam->fresh()->name);

        $yeoksam = $this->yeoksam->fresh();
        $this->assertEquals('스트롱핏 역삼점', $yeoksam->name);
        $this->assertEquals(['수건 제공'], CenterFacility::query()->where('center_id', $yeoksam->id)->pluck('name')->all());
        $this->assertCount(1, $yeoksam->getMedia('photo_imgs'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_헬스장_이름과_주소를_비울_수_없다()
    {
        $this->updateCenter($this->centerForm(['name' => '', 'address' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'address']);

        $this->assertEquals('스트롱핏 강남점', $this->gangnam->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_헬스장_정보_API_를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs(Trainer::factory()->create());

        $this->json('get', '/api/owner/center')->assertStatus(401);
        $this->json('patch', '/api/owner/center', $this->centerForm())->assertStatus(401);

        $this->assertEquals('스트롱핏 강남점', $this->gangnam->fresh()->name);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자 센터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_센터_목록을_조회할_수_있다()
    {
        $this->actingAs($this->admin, 'admin');

        $this->json('get', '/api/admin/centers')->assertStatus(200)->assertJsonCount(6, 'data');

        // word 는 이름과 가입 코드를 찾는다
        $this->json('get', '/api/admin/centers', ['word' => '스트롱'])->assertStatus(200)->assertJsonCount(2, 'data');
        $this->json('get', '/api/admin/centers', ['word' => 'KS48'])
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'KS482');

        // 기간은 가입일(created_at)
        $this->gangnam->forceFill(['created_at' => now()->subDays(10)])->save();
        $this->json('get', '/api/admin/centers', ['started_at' => today()->subDays(11)->toDateString(), 'ended_at' => today()->subDays(9)->toDateString()])
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->gangnam->id);

        $names = collect($this->json('get', '/api/admin/centers', ['order_by' => 'name', 'order_direction' => 'asc'])->json('data'))->pluck('name');
        $this->assertEquals('PT스튜디오 25', $names->first());

        // 정렬은 id, name, created_at 만 받는다
        $this->json('get', '/api/admin/centers', ['order_by' => 'no_such_column'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/centers', ['per_page' => 4])->assertStatus(200)->assertJsonCount(4, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표의_지금_센터가_내_지점이_아니면_지금_센터가_없는_것으로_본다()
    {
        // 지금 센터 칸이 다른 대표의 지점을 가리켜도 그 지점의 정보, 결제, 상품을 다루지 못한다
        $this->owner->update(['center_id' => $this->seolleung->id]);
        $this->actingAs($this->owner);

        foreach (['/api/owner/center', '/api/owner/payments', '/api/owner/membership-products', '/api/owner/center-hours?type=OPERATION'] as $uri) {
            $this->json('get', $uri)
                ->assertStatus(403)
                ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        }

        $this->json('patch', '/api/owner/center', $this->centerForm())->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        $this->assertEquals('짐무드 선릉점', $this->seolleung->fresh()->name);

        // 내 지점을 고르면 다시 쓴다
        $this->json('patch', "/api/owner/centers/{$this->gangnam->id}/select")->assertStatus(200);
        $this->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_센터_상세를_조회할_수_있다()
    {
        $this->addFacilities($this->gangnam, ['PT룸']);
        $this->owner->delete();

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/centers/{$this->gangnam->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.code', 'KS482')
            ->assertJsonPath('data.business_number', '1234567890')
            ->assertJsonPath('data.beacon_major', 1)
            // 대표가 탈퇴해도 이름이 보인다
            ->assertJsonPath('data.owner.name', '박지훈')
            ->assertJsonPath('data.facilities.0.name', 'PT룸');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_센터_정보를_수정할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
                'name' => '스트롱핏 강남 본점',
                'business_number' => '1112223333',
                'contact' => '02-555-6666',
                'address' => '서울 강남구 강남대로 1',
                'latitude' => 37.4,
                'longitude' => 127.1,
                'introduction' => '관리자가 고친 소개',
                'beacon_major' => 65535,
                'code' => 'ZZZZZ',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '스트롱핏 강남 본점');

        $center = $this->gangnam->fresh();
        $this->assertEquals('스트롱핏 강남 본점', $center->name);
        $this->assertEquals('1112223333', $center->business_number);
        $this->assertEquals('025556666', $center->contact);
        $this->assertEquals('서울 강남구 강남대로 1', $center->address);
        $this->assertEquals(37.4, (float) $center->latitude);
        $this->assertEquals(127.1, (float) $center->longitude);
        $this->assertEquals('관리자가 고친 소개', $center->introduction);
        $this->assertEquals(65535, $center->beacon_major);
        // 가입 코드는 대표 로그인 식별자라 바뀌지 않는다
        $this->assertEquals('KS482', $center->code);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표_전화를_하이픈을_넣어_보내도_숫자만_저장한다()
    {
        $form = ['name' => '스트롱핏 강남점', 'business_number' => '1234567890', 'address' => '서울 강남구 테헤란로 123, 5층'];

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/centers/{$this->gangnam->id}", [...$form, 'contact' => '02-9876-5432'])
            ->assertStatus(200)
            ->assertJsonPath('data.contact', '0298765432');

        foreach (['abc', '-', '02--9876-5432'] as $contact) {
            $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [...$form, 'contact' => $contact])
                ->assertStatus(422)
                ->assertJsonValidationErrors('contact');
        }

        $this->assertEquals('0298765432', $this->gangnam->fresh()->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_다른_센터가_쓰는_비콘_번호를_넣을_수_없다()
    {
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
                'name' => '스트롱핏 강남점',
                'business_number' => '1234567890',
                'address' => '서울 강남구 테헤란로 123, 5층',
                'beacon_major' => 2,
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', '다른 센터가 쓰고 있는 비콘입니다.');

        $this->assertEquals(1, $this->gangnam->fresh()->beacon_major);

        // 자기 번호를 그대로 보내면 저장된다
        $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
            'name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'beacon_major' => 1,
        ])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_센터_비콘_UUID_를_넣을_수_있다()
    {
        $this->actingAs($this->admin, 'admin');

        $update = fn (array $beacon) => $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
            'name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 123, 5층',
            ...$beacon,
        ]);

        // 소문자로 넣어도 대문자로 저장하고, 번호는 비울 수 있다 (그 UUID 비콘 모두)
        $update(['beacon_uuid' => 'fda50693-a4e2-4fb1-afcf-c6eb07647825', 'beacon_major' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.beacon_uuid', 'FDA50693-A4E2-4FB1-AFCF-C6EB07647825');
        $this->assertNull($this->gangnam->fresh()->beacon_major);

        // UUID 와 번호를 모두 비우면 비콘이 없는 센터가 된다
        $update(['beacon_uuid' => null, 'beacon_major' => null])->assertStatus(200);
        $this->assertNull($this->gangnam->fresh()->beacon_uuid);

        // 번호만 넣을 수는 없다
        $update(['beacon_uuid' => null, 'beacon_major' => 5])
            ->assertStatus(403)
            ->assertJsonPath('message', '비콘 번호는 비콘 UUID 와 같이 넣어주세요.');
        $this->assertNull($this->gangnam->fresh()->beacon_major);

        // UUID 모양이 아니면 받지 않는다
        foreach (['abc', 'FDA50693A4E24FB1AFCFC6EB07647825', 0] as $beaconUuid) {
            $update(['beacon_uuid' => $beaconUuid, 'beacon_major' => 1])->assertStatus(422)->assertJsonValidationErrors('beacon_uuid');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_UUID_와_번호가_겹치는_비콘을_다른_센터에_넣을_수_없다()
    {
        $centerUuid = 'FDA50693-A4E2-4FB1-AFCF-C6EB07647825';
        $this->yeoksam->update(['beacon_uuid' => $centerUuid, 'beacon_major' => 3]);
        $this->actingAs($this->admin, 'admin');

        $update = fn (?string $beaconUuid, ?int $beaconMajor) => $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
            'name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'beacon_uuid' => $beaconUuid,
            'beacon_major' => $beaconMajor,
        ]);

        // 같은 UUID 에 같은 번호, 또는 번호를 비우면(그 UUID 비콘 모두) 역삼점 비콘과 겹친다
        foreach ([3, null] as $beaconMajor) {
            $update($centerUuid, $beaconMajor)->assertStatus(403)->assertJsonPath('message', '다른 센터가 쓰고 있는 비콘입니다.');
        }
        $this->assertEquals(self::BEACON_UUID, $this->gangnam->fresh()->beacon_uuid);

        // 같은 UUID 라도 번호가 다르면 된다. 다른 UUID 면 같은 번호 3 도 된다
        $update($centerUuid, 4)->assertStatus(200);
        $update('C2A94B61-726C-4954-9C7C-EB12BC5B9F3E', 3)->assertStatus(200);
        $this->assertEquals('C2A94B61-726C-4954-9C7C-EB12BC5B9F3E', $this->gangnam->fresh()->beacon_uuid);

        // 역삼점이 번호를 비우면 그 UUID 의 다른 번호도 겹친다
        $this->yeoksam->update(['beacon_major' => null]);
        $update($centerUuid, 4)->assertStatus(403)->assertJsonPath('message', '다른 센터가 쓰고 있는 비콘입니다.');
        $this->assertEquals('C2A94B61-726C-4954-9C7C-EB12BC5B9F3E', $this->gangnam->fresh()->beacon_uuid);
        $this->assertEquals(3, $this->gangnam->fresh()->beacon_major);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_범위를_벗어난_비콘_번호를_넣을_수_없다()
    {
        $this->actingAs($this->admin, 'admin');

        foreach ([-1, 65536, 'abc'] as $beaconMajor) {
            $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
                'name' => '스트롱핏 강남점',
                'business_number' => '1234567890',
                'address' => '서울 강남구 테헤란로 123, 5층',
                'beacon_major' => $beaconMajor,
            ])->assertStatus(422)->assertJsonValidationErrors('beacon_major');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원과_트레이너가_없는_센터를_삭제할_수_있다()
    {
        // 지운 명부 행과 퇴사한 소속만 있는 센터는 지울 수 있다
        CenterUser::factory()->create(['center_id' => $this->coregym->id])->delete();
        CenterTrainer::factory()->resigned()->create(['center_id' => $this->coregym->id]);
        $this->owner->update(['center_id' => $this->yeoksam->id]);
        $coregymOwner = $this->coregym->owner;

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/centers', ['ids' => [$this->yeoksam->id, $this->coregym->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted('centers', ['id' => $this->yeoksam->id]);
        $this->assertSoftDeleted('centers', ['id' => $this->coregym->id]);

        // 지운 센터를 지금 센터로 둔 대표는 남은 지점 중 id 가 가장 작은 지점으로, 없으면 비운다
        $this->assertEquals($this->gangnam->id, $this->owner->fresh()->center_id);
        $this->assertNull($coregymOwner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_지운_센터의_비콘_번호는_다른_센터에_줄_수_있다()
    {
        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/centers', ['ids' => [$this->yeoksam->id]])
            ->assertStatus(200);

        $this->json('patch', "/api/admin/centers/{$this->gangnam->id}", [
            'name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'beacon_major' => 2,
        ])->assertStatus(200);

        $this->assertEquals(2, $this->gangnam->fresh()->beacon_major);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원이나_트레이너가_있는_센터를_삭제할_수_없다()
    {
        CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->onLeave()->create(['center_id' => $this->seolleung->id]);

        $this->actingAs($this->admin, 'admin');

        foreach ([[$this->gangnam->id, $this->coregym->id], [$this->seolleung->id, $this->coregym->id]] as $ids) {
            $this->json('delete', '/api/admin/centers', ['ids' => $ids])
                ->assertStatus(403)
                ->assertJsonPath('message', '회원이나 트레이너가 있는 센터는 삭제할 수 없습니다.');
        }

        // 하나도 지우지 않는다
        $this->assertEquals(0, Center::onlyTrashed()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_센터_API_를_쓸_수_없다()
    {
        $this->actingAs($this->owner)->json('get', '/api/admin/centers')->assertStatus(401);
    }
}
