<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\CenterTossKey;
use App\Models\Owner;
use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;

class OwnerTossKeysTest extends BaseTestCase
{
    private const LOCAL_CLIENT_URL = 'http://localhost:3000';

    private const DEV_CLIENT_URL = 'https://app.dev.prot.co.kr';

    private const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.client_url' => self::DEV_CLIENT_URL]);

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);
    }

    private function register(mixed $clientKey, mixed $secretKey)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center/toss-key', ['client_key' => $clientKey, 'secret_key' => $secretKey]);
    }

    private function unregister()
    {
        return $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터에_토스페이먼츠_키를_등록하고_센터_정보에는_클라이언트_키만_보인다()
    {
        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.toss_client_key', null);

        $response = $this->register('live_gck_gangnam', 'live_gsk_gangnam')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_gangnam');
        $this->assertStringNotContainsString('live_gsk_gangnam', $response->getContent());

        $showResponse = $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_gangnam');
        $this->assertStringNotContainsString('live_gsk_gangnam', $showResponse->getContent());

        $tossKey = CenterTossKey::query()->sole();
        $this->assertEquals([$this->gangnam->id, 'live_gck_gangnam', 'live_gsk_gangnam'], [$tossKey->center_id, $tossKey->client_key, $tossKey->secret_key]);
        $this->assertNotEquals('live_gsk_gangnam', DB::table('center_toss_keys')->value('secret_key'));

        $this->assertNull($this->yeoksam->tossKey);

        $this->actingAs($this->user)->json('get', "/api/centers/{$this->gangnam->id}")->assertStatus(200)->assertJsonMissingPath('data.toss_client_key');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_클라이언트_키는_시크릿_키만_바꾸고_다른_클라이언트_키는_쓰던_키를_지운_행으로_남긴다()
    {
        $this->register('live_gck_shopA', 'live_gsk_shopA')->assertStatus(200);
        $shopAKey = CenterTossKey::query()->sole();

        $this->register('live_gck_shopA', 'live_gsk_shopA_reissued')->assertStatus(200);
        $this->assertEquals([$shopAKey->id, 'live_gsk_shopA_reissued'], [CenterTossKey::query()->sole()->id, CenterTossKey::query()->sole()->secret_key]);

        $this->register('live_gck_shopB', 'live_gsk_shopB')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_shopB');
        $this->assertEquals(['live_gck_shopB'], CenterTossKey::query()->pluck('client_key')->all());
        $this->assertSoftDeleted('center_toss_keys', ['id' => $shopAKey->id]);

        $this->register('live_gck_shopA', 'live_gsk_shopA_again')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_shopA');
        $this->assertEquals([$shopAKey->id, 'live_gsk_shopA_again'], [CenterTossKey::query()->sole()->id, CenterTossKey::query()->sole()->secret_key]);
        $this->assertEquals(2, CenterTossKey::withTrashed()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_등록을_해제하면_키가_지운_행으로_남고_센터_정보의_클라이언트_키가_빈다()
    {
        $this->register('live_gck_gangnam', 'live_gsk_gangnam')->assertStatus(200);

        $this->unregister()->assertStatus(200)->assertJsonPath('data.toss_client_key', null);

        $this->assertEquals([0, 1], [CenterTossKey::query()->count(), CenterTossKey::withTrashed()->count()]);
        $this->actingAs($this->owner)->json('get', '/api/owner/center')->assertStatus(200)->assertJsonPath('data.toss_client_key', null);

        $this->unregister()->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 테스트_키와_API_개별_연동_키는_받지_않는다()
    {
        $clientKeyMessage = '클라이언트 키는 live_gck_ 로 시작하는 라이브 키를 입력해주세요. 토스페이먼츠 개발자센터 API 키 메뉴의 주문서형, 결제창형 연동 키입니다.';

        $this->register('test_gck_shop', 'test_gsk_shop')
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'client_key' => $clientKeyMessage,
                'secret_key' => '시크릿 키는 live_gsk_ 로 시작하는 라이브 키를 입력해주세요.',
            ]);

        $this->register('live_ck_shop', 'live_sk_shop')->assertStatus(422)->assertJsonValidationErrors(['client_key' => $clientKeyMessage, 'secret_key']);

        $this->register('', null)->assertStatus(422)->assertJsonValidationErrors(['client_key' => '클라이언트 키를 입력해주세요.', 'secret_key' => '시크릿 키를 입력해주세요.']);
        $this->register(0, ['live_gsk_shop'])->assertStatus(422)->assertJsonValidationErrors(['client_key', 'secret_key']);
        $this->register('live_gck_' . str_repeat('a', CenterTossKey::KEY_MAX_LENGTH), 'live_gsk_shop')->assertStatus(422)->assertJsonValidationErrors('client_key');

        $this->assertEquals(0, CenterTossKey::withTrashed()->count());

        $this->register(' live_gck_shop ', 'live_gsk_shop ')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_shop');
        $this->assertEquals('live_gsk_shop', CenterTossKey::query()->sole()->secret_key);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로컬_개발서버_운영서버_모두_라이브_키만_받는다()
    {
        foreach ([self::LOCAL_CLIENT_URL, self::DEV_CLIENT_URL, self::PROD_CLIENT_URL] as $clientUrl) {
            config(['app.client_url' => $clientUrl]);

            $this->register('test_gck_shop', 'test_gsk_shop')->assertStatus(422)->assertJsonValidationErrors(['client_key', 'secret_key']);
            $this->register('live_gck_shop', 'live_gsk_shop')->assertStatus(200)->assertJsonPath('data.toss_client_key', 'live_gck_shop');
        }

        $this->assertEquals(['live_gck_shop'], CenterTossKey::withTrashed()->pluck('client_key')->all());
    }
}
