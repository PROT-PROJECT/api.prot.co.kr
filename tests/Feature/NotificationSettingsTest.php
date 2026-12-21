<?php

namespace Tests\Feature;

use App\Enums\NotificationSettingType;
use App\Models\NotificationSetting;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

class NotificationSettingsTest extends BaseTestCase
{
    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trainer = Trainer::factory()->create();
    }

    private function getSettings(string $uri): array
    {
        return collect($this->json('get', $uri)->assertStatus(200)->json('data'))
            ->mapWithKeys(fn (array $setting) => [$setting['type'] => $setting['is_enabled']])
            ->all();
    }

    private function changeSetting(string $type, mixed $isEnabled, string $uri = '/api/notification-settings')
    {
        return $this->json('patch', $uri, ['type' => $type, 'is_enabled' => $isEnabled]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_알림_설정을_조회할_수_있다()
    {
        NotificationSetting::factory()->for($this->other, 'account')->create(['type' => NotificationSettingType::NEWS, 'is_enabled' => 0]);

        $this->assertSame([
            NotificationSettingType::PUSH => 1,
            NotificationSettingType::NEWS => 1,
            NotificationSettingType::PROMOTION => 0,
            NotificationSettingType::MESSAGE => 1,
            NotificationSettingType::ATTENDANCE => 1,
            NotificationSettingType::PT_REQUEST_RESULT => 1,
        ], $this->getSettings('/api/notification-settings'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_알림_설정을_바꿀_수_있다()
    {
        $response = $this->changeSetting(NotificationSettingType::NEWS, false)->assertStatus(200);

        $this->assertCount(6, $response->json('data'));
        $this->assertEquals(0, collect($response->json('data'))->firstWhere('type', NotificationSettingType::NEWS)['is_enabled']);
        $this->assertEquals(0, $this->user->notificationSettings()->where('type', NotificationSettingType::NEWS)->sole()->is_enabled);

        $this->changeSetting(NotificationSettingType::NEWS, true)->assertStatus(200);

        $this->assertEquals(1, $this->user->notificationSettings()->count());
        $this->assertEquals(1, $this->getSettings('/api/notification-settings')[NotificationSettingType::NEWS]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_항목을_처음_바꾸는_요청이_겹쳐도_행은_하나다()
    {
        $isOtherRequestSaved = false;

        DB::beforeExecuting(function (string $query) use (&$isOtherRequestSaved) {
            if ($isOtherRequestSaved || !Str::startsWith($query, 'insert into "notification_settings"')) {
                return;
            }

            $isOtherRequestSaved = true;
            DB::table('notification_settings')->insert([
                'account_type' => $this->user->getMorphClass(),
                'account_id' => $this->user->id,
                'type' => NotificationSettingType::NEWS,
                'is_enabled' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->changeSetting(NotificationSettingType::NEWS, false)->assertStatus(200);

        $this->assertTrue($isOtherRequestSaved);
        $this->assertEquals(0, $this->user->notificationSettings()->where('type', NotificationSettingType::NEWS)->sole()->is_enabled);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_프로모션을_켜고_끄면_마케팅_수신_동의가_바뀐다()
    {
        $this->freezeSecond();

        $this->changeSetting(NotificationSettingType::PROMOTION, true)
            ->assertStatus(200)
            ->assertJsonPath('data.2.type', NotificationSettingType::PROMOTION)
            ->assertJsonPath('data.2.is_enabled', 1);

        $agreedAt = now()->format('Y-m-d H:i:s');
        $this->assertEquals($agreedAt, Carbon::parse($this->user->refresh()->marketing_agreed_at)->format('Y-m-d H:i:s'));

        $this->travel(1)->hours();
        $this->changeSetting(NotificationSettingType::PROMOTION, true)->assertStatus(200);
        $this->assertEquals($agreedAt, Carbon::parse($this->user->refresh()->marketing_agreed_at)->format('Y-m-d H:i:s'));

        $this->changeSetting(NotificationSettingType::PROMOTION, false)
            ->assertStatus(200)
            ->assertJsonPath('data.2.is_enabled', 0);

        $this->assertNull($this->user->refresh()->marketing_agreed_at);
        $this->assertFalse(NotificationSetting::query()->where('type', NotificationSettingType::PROMOTION)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_알림_설정_항목을_바꿀_수_없다()
    {
        $this->changeSetting(NotificationSettingType::PT_BOOKING, false)->assertStatus(422)->assertJsonValidationErrors('type');

        $this->assertEquals(0, NotificationSetting::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_켜고_끄는_값이_아니면_알림_설정을_바꿀_수_없다()
    {
        $this->changeSetting(NotificationSettingType::NEWS, 'off')->assertStatus(422)->assertJsonValidationErrors('is_enabled');
        $this->json('patch', '/api/notification-settings', ['type' => NotificationSettingType::NEWS])->assertStatus(422)->assertJsonValidationErrors('is_enabled');

        $this->assertEquals(0, NotificationSetting::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_알림_설정을_조회할_수_있다()
    {
        $this->actingAs($this->trainer);

        $this->assertSame([
            NotificationSettingType::PUSH => 1,
            NotificationSettingType::NEWS => 1,
            NotificationSettingType::PROMOTION => 0,
            NotificationSettingType::MESSAGE => 1,
            NotificationSettingType::ATTENDANCE => 1,
            NotificationSettingType::PT_BOOKING => 1,
        ], $this->getSettings('/api/trainer/notification-settings'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_알림_설정을_바꿀_수_있다()
    {
        $this->actingAs($this->trainer);

        $this->changeSetting(NotificationSettingType::PT_BOOKING, false, '/api/trainer/notification-settings')
            ->assertStatus(200)
            ->assertJsonPath('data.5.type', NotificationSettingType::PT_BOOKING)
            ->assertJsonPath('data.5.is_enabled', 0);

        $this->assertEquals(0, $this->trainer->notificationSettings()->where('type', NotificationSettingType::PT_BOOKING)->sole()->is_enabled);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너와_같은_id의_회원_알림_설정은_따로다()
    {
        $this->assertEquals($this->user->id, $this->trainer->id);

        $this->actingAs($this->trainer)
            ->changeSetting(NotificationSettingType::NEWS, false, '/api/trainer/notification-settings')
            ->assertStatus(200);

        $this->actingAs($this->user);
        $this->assertEquals(1, $this->getSettings('/api/notification-settings')[NotificationSettingType::NEWS]);
        $this->assertEquals(0, $this->user->notificationSettings()->count());

        $this->changeSetting(NotificationSettingType::NEWS, false)->assertStatus(200);
        $this->assertEquals(2, NotificationSetting::query()->where('type', NotificationSettingType::NEWS)->count());

        $this->actingAs($this->trainer);
        $this->assertEquals(0, $this->getSettings('/api/trainer/notification-settings')[NotificationSettingType::NEWS]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_알림_설정_항목을_바꿀_수_없다()
    {
        $this->actingAs($this->trainer);

        $this->changeSetting(NotificationSettingType::PT_REQUEST_RESULT, false, '/api/trainer/notification-settings')
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_type을_조회할_수_있다()
    {
        $this->json('get', '/api/notification-settings')
            ->assertStatus(200)
            ->assertJsonPath('data.0.type', NotificationSettingType::PUSH)
            ->assertJsonPath('data.5.type', NotificationSettingType::PT_REQUEST_RESULT);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_is_enabled를_조회할_수_있다()
    {
        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::PUSH, 'is_enabled' => 0]);

        $this->json('get', '/api/notification-settings')
            ->assertStatus(200)
            ->assertJsonPath('data.0.is_enabled', 0)
            ->assertJsonPath('data.1.is_enabled', 1);
    }
}
