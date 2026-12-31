<?php

namespace Tests\Feature;

use App\Enums\ClientPlatform;
use App\Enums\ConsentDocument;
use App\Enums\Gender;
use App\Enums\NotificationSettingType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\ConsentRecord;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;

class ConsentRecordsTest extends BaseTestCase
{
    const CONTACT = '01012345678';

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
        $this->trainer = Trainer::factory()->create();
    }

    private function iosHeaders(): array
    {
        return [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::IOS];
    }

    private function getRecords(User|Trainer $account): array
    {
        return $account->consentRecords()->orderBy('id')->get()
            ->map(fn (ConsentRecord $record) => [$record->document, $record->version, $record->center_id, $record->platform, $record->agreed_at, $record->withdrawn_at])
            ->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_가입은_서비스_이용약관과_고른_마케팅_동의를_지금_버전과_동의한_곳으로_남긴다()
    {
        $this->logout();
        $form = ['name' => '이지훈', 'contact' => self::CONTACT, 'agrees' => ['age' => 1, 'terms' => 1, 'privacy' => 1, 'marketing' => 1]];

        $this->verifyContact(self::CONTACT);
        $this->json('post', '/api/sign-up', $form, $this->iosHeaders())->assertStatus(200);

        $this->assertEquals([
            [ConsentDocument::USER_TERMS, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-05 10:00:00', null],
            [ConsentDocument::MARKETING, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-05 10:00:00', null],
        ], $this->getRecords(User::query()->where('contact', self::CONTACT)->firstOrFail()));

        $otherContact = '01087654321';
        $this->verifyContact($otherContact);
        $this->json('post', '/api/sign-up', [...$form, 'contact' => $otherContact, 'agrees' => [...$form['agrees'], 'marketing' => 0]], [Constants::CLIENT_PLATFORM_HEADER => 'windows'])->assertStatus(200);

        $this->assertEquals([
            [ConsentDocument::USER_TERMS, ConsentRecord::CURRENT_VERSION, null, null, '2027-01-05 10:00:00', null],
        ], $this->getRecords(User::query()->where('contact', $otherContact)->firstOrFail()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 가입에서_고른_위치_동의만_시각과_기록을_남긴다()
    {
        $this->logout();
        $form = ['name' => '이지훈', 'contact' => self::CONTACT, 'agrees' => ['age' => 1, 'terms' => 1, 'privacy' => 1, 'location' => 1]];

        $this->verifyContact(self::CONTACT);
        $this->json('post', '/api/sign-up', $form, $this->iosHeaders())->assertStatus(200);

        $user = User::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertNotNull($user->location_agreed_at);
        $this->assertNull($user->marketing_agreed_at);
        $this->assertEquals([
            [ConsentDocument::USER_TERMS, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-05 10:00:00', null],
            [ConsentDocument::LOCATION_TERMS, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-05 10:00:00', null],
        ], $this->getRecords($user));

        // 고르지 않았거나 예전 화면처럼 값을 보내지 않으면 동의로 남기지 않는다
        foreach (['01087654321' => ['location' => 0], '01011112222' => [], '01022223333' => ['location' => '0'], '01033334444' => ['location' => '']] as $contact => $agrees) {
            $contact = (string) $contact;
            $this->verifyContact($contact);
            $this->json('post', '/api/sign-up', [...$form, 'contact' => $contact, 'agrees' => ['age' => 1, 'terms' => 1, 'privacy' => 1, ...$agrees]])->assertStatus(200);
            $declined = User::query()->where('contact', $contact)->firstOrFail();
            $this->assertNull($declined->location_agreed_at);
            $this->assertSame([ConsentDocument::USER_TERMS], array_column($this->getRecords($declined), 0));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_가입은_서비스_이용약관과_프로필_공개_동의를_남긴다()
    {
        $this->logout();
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-up', [
            'name' => '김민수',
            'gender' => Gender::MALE,
            'contact' => self::CONTACT,
            'agrees' => ['terms' => 1, 'privacy' => 1, 'profile' => 1],
        ], [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::ANDROID])->assertStatus(200);

        $this->assertEquals([
            [ConsentDocument::TRAINER_TERMS, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::ANDROID, '2027-01-05 10:00:00', null],
            [ConsentDocument::TRAINER_PROFILE, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::ANDROID, '2027-01-05 10:00:00', null],
        ], $this->getRecords(Trainer::query()->where('contact', self::CONTACT)->firstOrFail()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처음_연결하는_센터마다_개인정보_제3자_제공_동의를_남긴다()
    {
        $owner = Owner::factory()->create();
        $gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점']);
        $yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);
        $user = User::factory()->create(['center_id' => null]);
        $selectCenter = fn (Center $center) => $this->actingAs($user)->json('post', '/api/center-users', ['center_id' => $center->id, 'agrees' => ['third_party' => true]], $this->iosHeaders());

        $selectCenter($gangnam)->assertStatus(200);
        $this->travel(1)->hours();
        $selectCenter($yeoksam)->assertStatus(200);
        $this->travel(1)->hours();
        $selectCenter($gangnam)->assertStatus(200);

        $this->assertEquals([
            [ConsentDocument::CENTER_THIRD_PARTY, ConsentRecord::CENTER_SHARING_VERSION, $gangnam->id, ClientPlatform::IOS, '2027-01-05 10:00:00', null],
            [ConsentDocument::CENTER_THIRD_PARTY, ConsentRecord::CENTER_SHARING_VERSION, $yeoksam->id, ClientPlatform::IOS, '2027-01-05 11:00:00', null],
        ], $this->getRecords($user));

        $otherCenter = Center::factory()->create(['owner_id' => $owner->id]);
        $this->json('post', '/api/center-users', ['center_id' => $otherCenter->id, 'agrees' => ['third_party' => false]])->assertStatus(403);
        $this->assertEquals(2, $user->consentRecords()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예전_동의는_운영에서_동의를_받기_시작한_뒤의_센터_연결과_트레이너_가입만_채운다()
    {
        $center = Center::factory()->create();
        $linkedBefore = CenterUser::factory()->create(['center_id' => $center->id, 'linked_at' => '2026-12-15 10:00:00']);
        $linkedAfter = CenterUser::factory()->create(['center_id' => $center->id, 'linked_at' => '2026-12-15 14:00:00']);
        $trainerBefore = Trainer::factory()->create(['terms_agreed_at' => '2026-12-14 20:00:00']);
        $trainerAfter = Trainer::factory()->create(['terms_agreed_at' => '2026-12-15 14:00:00']);
        ConsentRecord::query()->delete();

        $migration = require database_path('migrations/2026_12_18_400001_create_consent_records_table.php');
        $migration->fillAgreedConsents();

        $hasRecord = fn (User|Trainer $account, string $document) => $account->consentRecords()->where('document', $document)->exists();
        $this->assertFalse($hasRecord(User::query()->findOrFail($linkedBefore->user_id), ConsentDocument::CENTER_THIRD_PARTY));
        $this->assertTrue($hasRecord(User::query()->findOrFail($linkedAfter->user_id), ConsentDocument::CENTER_THIRD_PARTY));
        $this->assertFalse($hasRecord($trainerBefore, ConsentDocument::TRAINER_PROFILE));
        $this->assertTrue($hasRecord($trainerAfter, ConsentDocument::TRAINER_PROFILE));
        $this->assertEquals(
            [[ConsentDocument::TRAINER_TERMS, null, null, null, '2026-12-14 20:00:00', null]],
            $this->getRecords($trainerBefore),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 위치기반서비스_이용약관은_처음_동의할_때만_남긴다()
    {
        foreach ([[$this->user, '/api/users/me'], [$this->trainer, '/api/trainer/trainers/me']] as [$account, $myInfoPath]) {
            $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
            $this->actingAs($account)->json('post', "{$myInfoPath}/location-agreement", [], [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::WEB])
                ->assertStatus(200)
                ->assertJsonPath('data.location_agreed_at', '2027-01-05 10:00:00');

            $this->travel(1)->days();
            $this->json('post', "{$myInfoPath}/location-agreement", [], [Constants::CLIENT_PLATFORM_HEADER => ClientPlatform::WEB])->assertStatus(200);

            $this->assertEquals([
                [ConsentDocument::LOCATION_TERMS, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::WEB, '2027-01-05 10:00:00', null],
            ], $this->getRecords($account));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 알림_설정_프로모션을_켜면_마케팅_동의를_끄면_철회를_남긴다()
    {
        foreach ([[$this->user, '/api/notification-settings'], [$this->trainer, '/api/trainer/notification-settings']] as [$account, $settingsPath]) {
            $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
            $account->update(['marketing_agreed_at' => null]);
            $changePromotion = fn (int $isEnabled) => $this->actingAs($account)->json('patch', $settingsPath, ['type' => NotificationSettingType::PROMOTION, 'is_enabled' => $isEnabled], $this->iosHeaders());

            $changePromotion(1)->assertStatus(200);
            $changePromotion(1)->assertStatus(200);
            $this->travel(1)->days();
            $changePromotion(0)->assertStatus(200);
            $this->travel(1)->days();
            $changePromotion(0)->assertStatus(200);
            $changePromotion(1)->assertStatus(200);

            $this->assertEquals([
                [ConsentDocument::MARKETING, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-05 10:00:00', '2027-01-06 10:00:00'],
                [ConsentDocument::MARKETING, ConsentRecord::CURRENT_VERSION, null, ClientPlatform::IOS, '2027-01-07 10:00:00', null],
            ], $this->getRecords($account));
            $this->assertEquals('2027-01-07 10:00:00', $account->fresh()->marketing_agreed_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_회원_트레이너_상세는_동의_기록을_최근_동의부터_주고_본인_응답에는_없다()
    {
        $center = Center::factory()->create(['owner_id' => Owner::factory()->create()->id, 'name' => '스트롱핏 강남점']);
        $this->user->consentRecords()->create(['document' => ConsentDocument::USER_TERMS, 'version' => null, 'agreed_at' => '2026-12-01 09:00:00']);
        $this->user->consentRecords()->create(['document' => ConsentDocument::CENTER_THIRD_PARTY, 'version' => ConsentRecord::CENTER_SHARING_VERSION, 'center_id' => $center->id, 'platform' => ClientPlatform::ANDROID, 'agreed_at' => '2027-01-02 09:00:00']);
        $this->user->consentRecords()->create(['document' => ConsentDocument::MARKETING, 'version' => ConsentRecord::CURRENT_VERSION, 'platform' => ClientPlatform::IOS, 'agreed_at' => '2027-01-03 09:00:00', 'withdrawn_at' => '2027-01-04 09:00:00']);
        $center->delete();
        $this->trainer->consentRecords()->create(['document' => ConsentDocument::TRAINER_TERMS, 'version' => ConsentRecord::CURRENT_VERSION, 'agreed_at' => '2027-01-01 09:00:00']);

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/users/{$this->user->id}")
            ->assertStatus(200)
            ->assertJsonCount(3, 'data.consent_records')
            ->assertJsonPath('data.consent_records.0.document', ConsentDocument::MARKETING)
            ->assertJsonPath('data.consent_records.0.platform', ClientPlatform::IOS)
            ->assertJsonPath('data.consent_records.0.withdrawn_at', '2027-01-04 09:00:00')
            ->assertJsonPath('data.consent_records.1.document', ConsentDocument::CENTER_THIRD_PARTY)
            ->assertJsonPath('data.consent_records.1.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.consent_records.2.document', ConsentDocument::USER_TERMS)
            ->assertJsonPath('data.consent_records.2.version', null)
            ->assertJsonPath('data.consent_records.2.center', null);

        $this->json('get', "/api/admin/trainers/{$this->trainer->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.consent_records.0.document', ConsentDocument::TRAINER_TERMS)
            ->assertJsonPath('data.consent_records.0.version', ConsentRecord::CURRENT_VERSION);

        $this->forgetLogin();
        $this->actingAs($this->user)->json('get', '/api/users/me')->assertStatus(200)->assertJsonMissingPath('data.consent_records');
        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/users')->assertStatus(200)->assertJsonMissingPath('data.0.consent_records');
    }

    public function test_accounts_see_only_their_own_consent_records()
    {
        $this->user->consentRecords()->create(['document' => ConsentDocument::MARKETING, 'version' => '2027-01-06', 'agreed_at' => '2027-01-03 09:00:00', 'withdrawn_at' => '2027-01-04 09:00:00']);
        $this->trainer->consentRecords()->create(['document' => ConsentDocument::TRAINER_TERMS, 'version' => '2027-01-06', 'agreed_at' => '2027-01-02 09:00:00']);

        $this->actingAs($this->user)->json('get', '/api/consent-records')->assertStatus(200)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document', ConsentDocument::MARKETING)
            ->assertJsonPath('data.0.withdrawn_at', '2027-01-04 09:00:00');
        $this->actingAs($this->trainer)->json('get', '/api/trainer/consent-records')->assertStatus(200)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.document', ConsentDocument::TRAINER_TERMS);
    }

    public function test_bumps_only_documents_whose_text_changed()
    {
        $this->assertSame('2027-01-06', ConsentRecord::versionOf(ConsentDocument::USER_TERMS));
        $this->assertSame('2027-01-06', ConsentRecord::versionOf(ConsentDocument::CENTER_THIRD_PARTY));
    }
}
