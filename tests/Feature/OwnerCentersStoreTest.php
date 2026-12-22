<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\CenterHour;
use App\Models\Owner;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;

/*
 * 대표 웹 헬스장 바꾸기 메뉴의 지점 추가 (정해야할것 대표-2, 00-3).
 * 대표 박지훈이 강남점으로 로그인한 채 역삼점을 더한다. 가입처럼 사업자 상태를 국세청에 확인하고 헬스장 코드를 발급하며 지금 센터를 새 지점으로 바꾼다
 */
class OwnerCentersStoreTest extends BaseTestCase
{
    const BUSINESS_NUMBER = '2208812345';

    private Owner $owner;

    private Center $gangnam;

    protected function setUp(): void
    {
        parent::setUp();

        // 국세청에 실제로 묻지 않는다. 응답은 테스트마다 Http::fake 로 정한다
        Http::preventStrayRequests();
        config(['services.nts.service_key' => 'test-service-key']);

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점', 'business_number' => '1234567890']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $this->form = [
            'center_name' => '스트롱핏 역삼점',
            'business_number' => self::BUSINESS_NUMBER,
            'address' => '서울 강남구 역삼로 45, 3층',
            'latitude' => 37.500622,
            'longitude' => 127.036456,
        ];
    }

    // 국세청 상태조회 응답. b_stt_cd 01 계속사업자, 02 휴업자, 03 폐업자, 등록되지 않은 번호는 빈 값이다 (OwnerAuthTest 와 같다)
    private function fakeBusinessStatus(string $statusCode): void
    {
        $statuses = ['01' => '계속사업자', '02' => '휴업자', '03' => '폐업자', '' => ''];

        Http::fake([
            'api.odcloud.kr/*' => Http::response([
                'request_cnt' => 1,
                'status_code' => 'OK',
                'data' => [[
                    'b_no' => $this->form['business_number'],
                    'b_stt' => $statuses[$statusCode],
                    'b_stt_cd' => $statusCode,
                    'tax_type' => $statusCode === '' ? '국세청에 등록되지 않은 사업자등록번호입니다.' : '부가가치세 일반과세자',
                ]],
            ]),
        ]);
    }

    private function storeCenter(array $form = [])
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/centers', [...$this->form, ...$form]);
    }

    private function findAddedCenter(): ?Center
    {
        return Center::query()->where('owner_id', $this->owner->id)->where('name', '스트롱핏 역삼점')->first();
    }

    private function assertNotAdded(): void
    {
        $this->assertNull($this->findAddedCenter());
        $this->assertEquals(1, Center::query()->count());
        $this->assertEquals($this->gangnam->id, $this->owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 계속사업자면_지점이_생기고_지금_센터가_새_지점이_된다()
    {
        $this->fakeBusinessStatus('01');

        $response = $this->storeCenter()->assertStatus(200);

        $center = $this->findAddedCenter();
        $this->assertNotNull($center);
        $this->assertEquals(self::BUSINESS_NUMBER, $center->business_number);
        $this->assertEquals('서울 강남구 역삼로 45, 3층', $center->address);
        $this->assertEquals(37.500622, (float) $center->latitude);
        $this->assertEquals(127.036456, (float) $center->longitude);
        $this->assertNull($center->contact);
        $this->assertNotEmpty($center->code);
        $this->assertNotEquals($this->gangnam->code, $center->code);

        $response->assertJsonPath('data.center_id', $center->id)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonPath('data.center.name', '스트롱핏 역삼점')
            ->assertJsonPath('data.center.code', $center->code);

        $this->assertEquals($center->id, $this->owner->fresh()->center_id);
        // 강남점은 그대로 박지훈의 지점이다
        $this->assertEquals($this->owner->id, $this->gangnam->fresh()->owner_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면이_예전_지점을_보내도_응답은_새_지점이다()
    {
        // 대표 웹은 요청마다 지금 보고 있는 지점(강남점)을 헤더로 보낸다. 응답이 강남점이면 화면이 새 지점으로 바뀌지 않는다
        $this->fakeBusinessStatus('01');

        $response = $this->actingAs($this->owner)
            ->json('post', '/api/owner/centers', $this->form, [Center::REQUEST_HEADER => (string) $this->gangnam->id])
            ->assertStatus(200);

        $center = $this->findAddedCenter();
        $response->assertJsonPath('data.center_id', $center->id)
            ->assertJsonPath('data.center.id', $center->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 새_지점에_운영_시간과_상담_시간이_8줄씩_생긴다()
    {
        $this->fakeBusinessStatus('01');

        $this->storeCenter()->assertStatus(200);

        $this->assertEquals(16, CenterHour::query()->where('center_id', $this->findAddedCenter()->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_지점과_같은_사업자_등록번호로도_추가된다()
    {
        $this->form['business_number'] = $this->gangnam->business_number;
        $this->fakeBusinessStatus('01');

        $this->storeCenter()->assertStatus(200);

        $this->assertEquals($this->gangnam->business_number, $this->findAddedCenter()->business_number);
    }

    public static function rejectedBusinessStatuses(): array
    {
        return [
            '휴업자' => ['02', '휴업 중인 사업자 등록번호입니다.'],
            '폐업자' => ['03', '폐업한 사업자 등록번호입니다.'],
            '국세청에 없는 번호' => ['', '국세청에 등록되지 않은 사업자 등록번호입니다.'],
        ];
    }

    // Http::fake 는 먼저 넣은 응답이 이겨서 상태마다 따로 돌린다
    #[\PHPUnit\Framework\Attributes\Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('rejectedBusinessStatuses')]
    public function 휴업_폐업_미등록_번호는_거절되고_지금_센터가_그대로다(string $statusCode, string $message)
    {
        $this->fakeBusinessStatus($statusCode);

        $this->storeCenter()->assertStatus(403)->assertJsonPath('message', $message);

        $this->assertNotAdded();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 국세청_응답이_실패면_거절된다()
    {
        Http::fake(['api.odcloud.kr/*' => Http::response([], 500)]);

        $this->storeCenter()->assertStatus(403)->assertJsonPath('message', '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.');

        $this->assertNotAdded();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 빈_칸과_잘못된_사업자_등록번호는_422()
    {
        $invalidForms = [
            ['center_name' => ''],
            ['address' => ''],
            ['business_number' => '12345'],
            // 숫자로 보낸 번호는 string 규칙에 걸린다
            ['business_number' => 2208812345],
            ['center_name' => str_repeat('가', 51)],
        ];

        foreach ($invalidForms as $invalidForm) {
            $this->storeCenter($invalidForm)->assertStatus(422);
        }

        Http::assertNothingSent();
        $this->assertNotAdded();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_401()
    {
        $this->logout();

        $this->json('post', '/api/owner/centers', $this->form)->assertStatus(401);

        $this->assertNotAdded();
    }
}
