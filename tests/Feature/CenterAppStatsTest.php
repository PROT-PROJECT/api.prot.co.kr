<?php

namespace Tests\Feature;

use App\Enums\ClientPlatform;
use App\Enums\DeviceOs;
use App\Enums\SubscriptionStatus;
use App\Enums\WithdrawReason;
use App\Models\AppInstall;
use App\Models\AppInstallClick;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterAppUsage;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Owner;
use App\Models\PtBooking;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class CenterAppStatsTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-30 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
    }

    private function callMemberApi(User $user, ?string $platform, array $headers = [])
    {
        $platformHeaders = $platform === null ? [] : [Constants::CLIENT_PLATFORM_HEADER => $platform];

        return $this->actingAs($user)->json('get', '/api/users/me', [], [...$platformHeaders, ...$headers]);
    }

    private function createLinkedUser(Center $center): User
    {
        $user = User::factory()->create(['center_id' => $center->id]);
        CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $user->id]);

        return $user;
    }

    private function createUsage(User $user, Center $center, string $platform, string $usedOn): void
    {
        CenterAppUsage::query()->create([
            'center_id' => $center->id,
            'center_user_id' => CenterUser::query()->where('center_id', $center->id)->where('user_id', $user->id)->value('id'),
            'platform' => $platform,
            'used_on' => $usedOn,
        ]);
    }

    private function createClick(?Center $center, string $deviceOs, string $createdAt): void
    {
        $click = AppInstallClick::query()->create(['center_id' => $center?->id, 'device_os' => $deviceOs]);
        $click->forceFill(['created_at' => $createdAt])->save();
    }

    private function getStats(array $params)
    {
        return $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/center-app-stats', $params);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_API_를_부르면_지금_센터를_쓴_날이_화면_종류마다_한_번_남는다()
    {
        $member = $this->createLinkedUser($this->gangnam);
        $centerUser = CenterUser::query()->where('user_id', $member->id)->firstOrFail();

        $this->callMemberApi($member, ClientPlatform::IOS)->assertStatus(200);
        $this->callMemberApi($member, ClientPlatform::IOS)->assertStatus(200);
        $this->assertEquals(1, CenterAppUsage::query()->count());
        $this->assertDatabaseHas('center_app_usages', [
            'center_id' => $this->gangnam->id,
            'center_user_id' => $centerUser->id,
            'platform' => ClientPlatform::IOS,
            'used_on' => '2027-01-30',
        ]);

        $this->callMemberApi($member, ClientPlatform::WEB)->assertStatus(200);
        $this->assertDatabaseHas('center_app_usages', ['center_user_id' => $centerUser->id, 'platform' => ClientPlatform::WEB, 'used_on' => '2027-01-30']);

        $this->travel(1)->days();
        $this->callMemberApi($member, ClientPlatform::IOS)->assertStatus(200);
        $this->assertDatabaseHas('center_app_usages', ['center_user_id' => $centerUser->id, 'platform' => ClientPlatform::IOS, 'used_on' => '2027-01-31']);
        $this->assertEquals(3, CenterAppUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면_종류_헤더가_없거나_모르는_값이면_남기지_않는다()
    {
        $member = $this->createLinkedUser($this->gangnam);

        $this->callMemberApi($member, null)->assertStatus(200);
        $this->callMemberApi($member, 'windows')->assertStatus(200);
        $this->callMemberApi($member, 'ios')->assertStatus(200);

        $this->assertEquals(0, CenterAppUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터_명부에_이어지지_않은_회원과_센터가_없는_회원은_남기지_않는다()
    {
        $removedMember = User::factory()->create(['center_id' => $this->gangnam->id]);
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $removedMember->id])->delete();
        $this->callMemberApi($removedMember, ClientPlatform::ANDROID)->assertStatus(200);

        $newMember = User::factory()->create(['center_id' => null]);
        $this->callMemberApi($newMember, ClientPlatform::ANDROID)->assertStatus(200);

        $this->assertEquals(0, CenterAppUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면이_보낸_센터로_남고_센터를_고르는_요청은_새로_고른_센터로_남는다()
    {
        $member = $this->createLinkedUser($this->gangnam);
        $yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $member->id]);

        $this->callMemberApi($member, ClientPlatform::ANDROID, ['X-Center-Id' => $this->yeoksam->id])->assertStatus(200);
        $this->assertDatabaseHas('center_app_usages', ['center_id' => $this->yeoksam->id, 'center_user_id' => $yeoksamCenterUser->id, 'platform' => ClientPlatform::ANDROID]);
        $this->assertDatabaseMissing('center_app_usages', ['center_id' => $this->gangnam->id]);

        $this->actingAs($member)->json('post', '/api/center-users', ['center_id' => $this->yeoksam->id], [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::WEB, 'X-Center-Id' => $this->gangnam->id])
            ->assertStatus(200);
        $this->assertDatabaseHas('center_app_usages', ['center_id' => $this->yeoksam->id, 'platform' => ClientPlatform::WEB]);
        $this->assertDatabaseMissing('center_app_usages', ['center_id' => $this->gangnam->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_센터별로_연결_회원_이용_회원_출석_PT_예약_설치_링크_클릭을_기간마다_본다()
    {
        $members = collect(range(1, 6))->map(fn () => $this->createLinkedUser($this->gangnam));
        CenterUser::factory()->create(['center_id' => $this->gangnam->id])->delete();
        $withdrawnMember = $this->createLinkedUser($this->gangnam);
        $withdrawnMember->delete();
        CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);

        $this->createUsage($members[0], $this->gangnam, ClientPlatform::IOS, '2027-01-24');
        $this->createUsage($members[0], $this->gangnam, ClientPlatform::ANDROID, '2027-01-30');
        $this->createUsage($members[0], $this->gangnam, ClientPlatform::IOS, '2027-01-30');
        foreach ($members->slice(1, 4) as $member) {
            $this->createUsage($member, $this->gangnam, ClientPlatform::ANDROID, '2027-01-29');
        }
        $this->createUsage($members[5], $this->gangnam, ClientPlatform::IOS, '2027-01-01');
        $this->createUsage($members[5], $this->gangnam, ClientPlatform::IOS, '2026-12-31');

        $this->createUsage($members[0], $this->gangnam, ClientPlatform::WEB, '2027-01-30');
        $this->createUsage($members[1], $this->gangnam, ClientPlatform::WEB, '2027-01-02');

        $centerUserIds = CenterUser::query()->where('center_id', $this->gangnam->id)->whereNotNull('user_id')->pluck('id');
        CheckIn::factory()->at(Carbon::parse('2027-01-30 07:00:00'))->create(['center_user_id' => $centerUserIds[0]]);
        CheckIn::factory()->at(Carbon::parse('2027-01-24 07:00:00'))->create(['center_user_id' => $centerUserIds[1]]);
        CheckIn::factory()->at(Carbon::parse('2027-01-01 07:00:00'))->create(['center_user_id' => $centerUserIds[1]]);
        CheckIn::factory()->at(Carbon::parse('2026-12-31 07:00:00'))->create(['center_user_id' => $centerUserIds[1]]);

        foreach (['2027-01-29 09:00:00', '2027-01-10 09:00:00', '2026-12-31 23:00:00'] as $createdAt) {
            $ptBooking = PtBooking::factory()->create(['center_user_id' => $centerUserIds[0]]);
            $ptBooking->forceFill(['created_at' => $createdAt])->save();
        }

        $this->createClick($this->gangnam, DeviceOs::IOS, '2027-01-30 09:00:00');
        $this->createClick($this->gangnam, DeviceOs::IOS, '2027-01-24 00:00:00');
        $this->createClick($this->gangnam, DeviceOs::ANDROID, '2027-01-28 09:00:00');
        $this->createClick($this->gangnam, DeviceOs::OTHER, '2027-01-28 09:00:00');
        $this->createClick($this->gangnam, DeviceOs::ANDROID, '2027-01-01 00:00:00');
        $this->createClick($this->gangnam, DeviceOs::ANDROID, '2026-12-31 23:59:59');

        $this->getStats(['period' => 7])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $this->gangnam->id)
            ->assertJsonPath('data.0.name', '스트롱핏 강남점')
            ->assertJsonPath('data.0.linked_member_count', 6)
            ->assertJsonPath('data.0.app_member_count', 5)
            ->assertJsonPath('data.0.web_member_count', null)
            ->assertJsonPath('data.0.check_in_count', 2)
            ->assertJsonPath('data.0.pt_booking_count', 1)
            ->assertJsonPath('data.0.install_click_count', 4)
            ->assertJsonPath('data.0.ios_install_click_count', 2)
            ->assertJsonPath('data.0.android_install_click_count', 1)
            ->assertJsonPath('data.0.other_install_click_count', 1)
            ->assertJsonPath('data.1.id', $this->yeoksam->id)
            ->assertJsonPath('data.1.linked_member_count', 0)
            ->assertJsonPath('data.1.app_member_count', 0)
            ->assertJsonPath('data.1.web_member_count', 0)
            ->assertJsonPath('data.1.install_click_count', 0);

        $this->getStats(['period' => 30])
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->gangnam->id)
            ->assertJsonPath('data.0.linked_member_count', 6)
            ->assertJsonPath('data.0.app_member_count', 6)
            ->assertJsonPath('data.0.web_member_count', null)
            ->assertJsonPath('data.0.check_in_count', 3)
            ->assertJsonPath('data.0.pt_booking_count', 2)
            ->assertJsonPath('data.0.install_click_count', 5)
            ->assertJsonPath('data.0.android_install_click_count', 2);

        $this->getStats(['period' => 30, 'word' => '역삼'])->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->yeoksam->id);
        $this->getStats(['period' => 30, 'order_by' => 'app_member_count', 'order_direction' => 'asc'])->assertStatus(200)->assertJsonPath('data.0.id', $this->yeoksam->id);
        $this->getStats(['period' => 30, 'order_by' => 'name', 'order_direction' => 'asc'])->assertStatus(200)->assertJsonPath('data.0.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기간과_정렬_칸은_정한_값만_받는다()
    {
        $this->getStats([])->assertStatus(422)->assertJsonValidationErrors('period');
        $this->getStats(['period' => 14])->assertStatus(422)->assertJsonValidationErrors('period');
        $this->getStats(['period' => 30, 'order_by' => 'contact'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/center-app-stats/summary', ['period' => 1])->assertStatus(422)->assertJsonValidationErrors('period');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정산_담당자와_회원은_센터별_앱_이용_현황을_볼_수_없다()
    {
        $settlementAdmin = Admin::factory()->settlement()->create();
        $this->actingAs($settlementAdmin, 'admin')->json('get', '/api/admin/center-app-stats', ['period' => 7])->assertStatus(403)->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE)->assertJsonMissingPath('data');
        $this->actingAs($settlementAdmin, 'admin')->json('get', '/api/admin/center-app-stats/summary', ['period' => 7])->assertStatus(403)->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE)->assertJsonMissingPath('data');

        $this->forgetLogin()->actingAs($this->user)->json('get', '/api/admin/center-app-stats', ['period' => 7])->assertStatus(401)->assertJsonMissingPath('data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 설치_유입_합계는_센터를_확인할_수_없는_클릭과_앱_첫_실행을_따로_준다()
    {
        $this->createClick($this->gangnam, DeviceOs::IOS, '2027-01-30 09:00:00');
        $this->createClick($this->yeoksam, DeviceOs::ANDROID, '2027-01-29 09:00:00');
        $this->createClick(null, DeviceOs::OTHER, '2027-01-28 09:00:00');
        $this->createClick(null, DeviceOs::ANDROID, '2026-12-31 09:00:00');
        $closedCenter = Center::factory()->create(['name' => '스트롱핏 선릉점']);
        $this->createClick($closedCenter, DeviceOs::IOS, '2027-01-27 09:00:00');
        $closedCenter->delete();

        foreach ([[ClientPlatform::IOS, '2027-01-30 09:00:00'], [ClientPlatform::ANDROID, '2027-01-29 09:00:00'], [ClientPlatform::ANDROID, '2027-01-24 00:00:00'], [ClientPlatform::IOS, '2026-12-31 09:00:00']] as [$platform, $createdAt]) {
            AppInstall::query()->create(['platform' => $platform])->forceFill(['created_at' => $createdAt])->save();
        }

        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/center-app-stats/summary', ['period' => 7])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2027-01-24')
            ->assertJsonPath('data.ended_on', '2027-01-30')
            ->assertJsonPath('data.install_click.total_count', 4)
            ->assertJsonPath('data.install_click.unattributed_count', 2)
            ->assertJsonPath('data.install_click.ios_count', 2)
            ->assertJsonPath('data.install_click.android_count', 1)
            ->assertJsonPath('data.install_click.other_count', 1)
            ->assertJsonPath('data.app_install.total_count', 3)
            ->assertJsonPath('data.app_install.ios_count', 1)
            ->assertJsonPath('data.app_install.android_count', 2)
            ->assertJsonPath('data.app_install.today_count', 1)
            ->assertJsonPath('data.sign_up.total_count', User::query()->where('created_at', '>=', '2027-01-24')->count())
            ->assertJsonPath('data.center_link.total_count', CenterUser::query()->whereNotNull('user_id')->where('linked_at', '>=', '2027-01-24')->count());

        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/center-app-stats/summary', ['period' => 30])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2027-01-01')
            ->assertJsonPath('data.install_click.total_count', 4)
            ->assertJsonPath('data.app_install.total_count', 3);

        $this->getStats(['period' => 7])->assertStatus(200)->assertJsonPath('meta.total', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장_연동_수에서_연동한_뒤_탈퇴한_회원은_뺀다()
    {
        $this->createLinkedUser($this->gangnam);
        $this->createLinkedUser($this->gangnam)->delete();

        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/center-app-stats/summary', ['period' => 7])
            ->assertStatus(200)
            ->assertJsonPath('data.center_link.total_count', 1)
            ->assertJsonPath('data.center_link.by_center', [['center_id' => $this->gangnam->id, 'count' => 1]]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그아웃과_탈퇴_요청도_정상_응답하고_이용_기록은_남기지_않는다()
    {
        foreach ([['post', '/api/logout', []], ['delete', '/api/users', ['withdraw_reason' => WithdrawReason::PRICE]]] as [$method, $uri, $data]) {
            $member = $this->createLinkedUser($this->gangnam);
            $headers = [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::IOS, 'Authorization' => 'Bearer ' . JWTAuth::fromUser($member)];

            $this->forgetLogin()->json($method, $uri, $data, $headers)->assertStatus(200);
        }

        $this->assertEquals(0, CenterAppUsage::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용요금_결제가_끝난_센터는_이용_기록을_남기지_않는다()
    {
        $member = $this->createLinkedUser($this->gangnam);
        $this->gangnam->subscription()->update(['is_exempt' => 0, 'status' => SubscriptionStatus::ENDED]);

        $this->callMemberApi($member, ClientPlatform::IOS)->assertStatus(200);
        $this->assertEquals(0, CenterAppUsage::query()->count());

        $this->gangnam->subscription()->update(['status' => SubscriptionStatus::ACTIVE]);
        $this->callMemberApi($member, ClientPlatform::IOS)->assertStatus(200);
        $this->assertDatabaseHas('center_app_usages', ['center_id' => $this->gangnam->id, 'platform' => ClientPlatform::IOS, 'used_on' => '2027-01-30']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숫자를_가린_이용_회원_수는_정렬에서도_대소가_드러나지_않는다()
    {
        $seolleung = Center::factory()->create(['name' => '스트롱핏 선릉점']);
        $samseong = Center::factory()->create(['name' => '스트롱핏 삼성점']);
        $jamsil = Center::factory()->create(['name' => '스트롱핏 잠실점']);

        foreach ([[$seolleung, 1, 4], [$samseong, 4, 1], [$jamsil, 6, 6]] as [$center, $appMemberCount, $webMemberCount]) {
            foreach (range(1, $appMemberCount) as $ignored) {
                $this->createUsage($this->createLinkedUser($center), $center, ClientPlatform::IOS, '2027-01-30');
            }
            foreach (range(1, $webMemberCount) as $ignored) {
                $this->createUsage($this->createLinkedUser($center), $center, ClientPlatform::WEB, '2027-01-30');
            }
        }
        $getCenterIds = fn (array $params) => collect($this->getStats(['period' => 7, ...$params])->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertSame([$jamsil->id, $seolleung->id, $samseong->id, $this->gangnam->id, $this->yeoksam->id], $getCenterIds([]));
        $this->assertSame([$jamsil->id, $samseong->id, $seolleung->id, $this->yeoksam->id, $this->gangnam->id], $getCenterIds(['order_by' => 'web_member_count', 'order_direction' => 'desc']));
        $this->assertSame([$this->gangnam->id, $this->yeoksam->id, $seolleung->id, $samseong->id, $jamsil->id], $getCenterIds(['order_by' => 'web_member_count', 'order_direction' => 'asc']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 설치_안내_링크_클릭은_센터와_기기_운영체제만_남고_없는_센터는_유입_경로_미확인이다()
    {
        $this->json('post', '/api/app-install-clicks', ['center_id' => $this->gangnam->id, 'device_os' => DeviceOs::ANDROID])->assertStatus(200);
        $this->assertDatabaseHas('app_install_clicks', ['center_id' => $this->gangnam->id, 'device_os' => DeviceOs::ANDROID]);

        $this->json('post', '/api/app-install-clicks', ['device_os' => DeviceOs::OTHER])->assertStatus(200);
        $this->json('post', '/api/app-install-clicks', ['center_id' => 999999, 'device_os' => DeviceOs::IOS])->assertStatus(200);
        $this->yeoksam->delete();
        $this->json('post', '/api/app-install-clicks', ['center_id' => $this->yeoksam->id, 'device_os' => DeviceOs::IOS])->assertStatus(200);
        $this->assertEquals(3, AppInstallClick::query()->whereNull('center_id')->count());

        $this->json('post', '/api/app-install-clicks', ['center_id' => $this->gangnam->id, 'device_os' => 'WINDOWS'])->assertStatus(422);
        $this->json('post', '/api/app-install-clicks', ['center_id' => 'gangnam', 'device_os' => DeviceOs::IOS])->assertStatus(422);
        $this->assertEquals(4, AppInstallClick::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 앱을_처음_켠_기록은_기기_종류만_남고_웹_브라우저는_받지_않는다()
    {
        $this->json('post', '/api/app-installs', ['platform' => ClientPlatform::IOS])->assertStatus(200);
        $this->assertDatabaseHas('app_installs', ['platform' => ClientPlatform::IOS]);

        $this->json('post', '/api/app-installs', ['platform' => ClientPlatform::WEB])->assertStatus(422);
        $this->json('post', '/api/app-installs', [])->assertStatus(422);
        $this->assertEquals(1, AppInstall::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터의_앱_이용_회원과_설치_링크_클릭을_기간마다_본다()
    {
        $owner = Owner::factory()->create();
        $this->gangnam->update(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $this->gangnam->id]);

        $members = collect(range(1, 7))->map(fn () => $this->createLinkedUser($this->gangnam));
        foreach ($members->take(6) as $member) {
            $this->createUsage($member, $this->gangnam, ClientPlatform::ANDROID, '2027-01-30');
        }
        $this->createUsage($members[6], $this->gangnam, ClientPlatform::IOS, '2027-01-02');
        $webMember = $this->createLinkedUser($this->gangnam);
        $this->createUsage($webMember, $this->gangnam, ClientPlatform::WEB, '2027-01-30');

        $this->createClick($this->gangnam, DeviceOs::IOS, '2027-01-29 09:00:00');
        $this->createClick($this->gangnam, DeviceOs::ANDROID, '2027-01-03 09:00:00');
        $this->createClick($this->yeoksam, DeviceOs::ANDROID, '2027-01-29 09:00:00');

        $this->actingAs($owner)->json('get', '/api/owner/center/app-stats')
            ->assertStatus(200)
            ->assertJsonPath('data.periods.0.days', 7)
            ->assertJsonPath('data.periods.0.app_member_count', 6)
            ->assertJsonPath('data.periods.0.install_click_count', 1)
            ->assertJsonPath('data.periods.1.days', 30)
            ->assertJsonPath('data.periods.1.app_member_count', 7)
            ->assertJsonPath('data.periods.1.install_click_count', 2);

        CenterAppUsage::query()->where('used_on', '2027-01-30')->where('platform', ClientPlatform::ANDROID)->limit(3)->delete();
        $this->actingAs($owner)->json('get', '/api/owner/center/app-stats')
            ->assertStatus(200)
            ->assertJsonPath('data.periods.0.app_member_count', null)
            ->assertJsonPath('data.periods.1.app_member_count', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_지운_명부_행을_다시_고른_회원은_새_행으로_이용해도_한_명으로_센다()
    {
        $owner = Owner::factory()->create();
        $this->gangnam->update(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $this->gangnam->id]);

        $members = collect(range(1, 5))->map(fn () => $this->createLinkedUser($this->gangnam));
        foreach ($members as $member) {
            $this->createUsage($member, $this->gangnam, ClientPlatform::ANDROID, '2027-01-28');
        }
        CenterUser::query()->where('user_id', $members[0]->id)->firstOrFail()->delete();
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $members[0]->id]);
        $this->createUsage($members[0], $this->gangnam, ClientPlatform::ANDROID, '2027-01-30');
        $this->assertEquals(2, CenterAppUsage::query()->whereIn('center_user_id', CenterUser::withTrashed()->where('user_id', $members[0]->id)->select('id'))->count());

        $this->actingAs($owner)->json('get', '/api/owner/center/app-stats')
            ->assertStatus(200)
            ->assertJsonPath('data.periods.0.app_member_count', 5)
            ->assertJsonPath('data.periods.1.app_member_count', 5);
        $this->getStats(['period' => 30])->assertStatus(200)->assertJsonPath('data.0.app_member_count', 5);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 삼십일이_지난_이용_기록과_설치_링크_클릭과_앱_첫_실행_기록은_매일_지운다()
    {
        $member = $this->createLinkedUser($this->gangnam);
        $this->createUsage($member, $this->gangnam, ClientPlatform::IOS, '2026-12-31');
        $this->createUsage($member, $this->gangnam, ClientPlatform::IOS, '2026-12-30');
        $this->createClick($this->gangnam, DeviceOs::IOS, '2026-12-31 00:00:00');
        $this->createClick($this->gangnam, DeviceOs::IOS, '2026-12-30 23:59:59');
        AppInstall::query()->create(['platform' => ClientPlatform::IOS])->forceFill(['created_at' => '2026-12-31 00:00:00'])->save();
        AppInstall::query()->create(['platform' => ClientPlatform::ANDROID])->forceFill(['created_at' => '2026-12-30 23:59:59'])->save();

        $this->artisan('model:prune', ['--model' => [CenterAppUsage::class, AppInstallClick::class, AppInstall::class]])->assertSuccessful();

        $this->assertDatabaseHas('center_app_usages', ['used_on' => '2026-12-31']);
        $this->assertDatabaseMissing('center_app_usages', ['used_on' => '2026-12-30']);
        $this->assertEquals(['2026-12-31 00:00:00'], AppInstallClick::query()->pluck('created_at')->all());
        $this->assertEquals([ClientPlatform::IOS], AppInstall::query()->pluck('platform')->all());

        $prune = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'model:prune') && Str::contains($event->command, 'CenterAppUsage'));
        $this->assertEquals('10 4 * * *', $prune->expression);
        $this->assertTrue(Str::contains($prune->command, AppInstallClick::class));
        $this->assertTrue(Str::contains($prune->command, AppInstall::class));
    }
}
