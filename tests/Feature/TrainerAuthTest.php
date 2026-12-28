<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\Gender;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\ContactVerification;
use App\Models\Owner;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 01 가입과 로그인: 트레이너 가입, 로그인, 로그아웃, 내 정보 (휴대폰 인증, 화면 없음. 정해야할것 00-2).
 * 트레이너는 trainers 표와 trainer 가드를 쓴다. 휴대폰 중복과 인증은 트레이너 표 안에서 본다 (같은 번호의 회원 계정과 따로다)
 */
class TrainerAuthTest extends BaseTestCase
{
    const CONTACT = '01012345678';

    protected function setUp(): void
    {
        parent::setUp();

        $this->logout();

        $this->form = [
            'name' => '김민수',
            'gender' => Gender::MALE,
            'contact' => '010-1234-5678',
            'agrees' => ['terms' => 1, 'privacy' => 1, 'profile' => 1, 'gender_collect' => 1, 'gender_public' => 1],
        ];
    }

    protected function tearDown(): void
    {
        StringUtils::createCodesUsing(null);

        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_가입은_필수_약관에_모두_동의해야_한다()
    {
        $this->verifyContact(self::CONTACT, Trainer::class);

        foreach (['terms', 'privacy', 'profile'] as $agree) {
            $form = $this->form;

            unset($form['agrees'][$agree]);
            $this->json('post', '/api/trainer/sign-up', $form)->assertStatus(422)->assertJsonValidationErrors("agrees.{$agree}");

            $form['agrees'][$agree] = 0;
            $this->json('post', '/api/trainer/sign-up', $form)->assertStatus(422)->assertJsonValidationErrors("agrees.{$agree}");
        }

        $this->assertFalse(Trainer::query()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 성별은_두_동의를_모두_받았을_때만_저장한다()
    {
        $this->verifyContact(self::CONTACT, Trainer::class);
        $form = $this->form;
        unset($form['agrees']['gender_public']);

        $this->json('post', '/api/trainer/sign-up', $form)->assertStatus(200);

        $trainer = Trainer::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertNull($trainer->gender);
        $this->assertFalse($trainer->consentRecords()->where('document', 'TRAINER_GENDER')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_휴대폰_인증을_마치고_트레이너로_가입할_수_있다()
    {
        $this->verifyContact(self::CONTACT, Trainer::class);

        $response = $this->json('post', '/api/trainer/sign-up', $this->form)->assertStatus(200);

        // 트레이너는 회원 표(users)가 아닌 trainers 에 생긴다
        $trainer = Trainer::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertFalse(User::query()->where('contact', self::CONTACT)->exists());
        $this->assertEquals('김민수', $trainer->name);
        $this->assertEquals(Gender::MALE, $trainer->gender);
        $this->assertNotNull($trainer->trainer_code);
        $this->assertNull($trainer->center_id);
        $this->assertNull($trainer->password);
        $this->assertNotNull($trainer->terms_agreed_at);

        // 빈 프로필이 같이 생긴다 (06. 경력, 소개는 프로필 편집에서 채운다)
        $trainerProfile = TrainerProfile::query()->where('trainer_id', $trainer->id)->sole();
        $this->assertEquals([null, null, null], [$trainerProfile->career_started_year, $trainerProfile->specialties, $trainerProfile->introduction]);

        // 트레이너 본인 응답이라 트레이너 코드가 있다. 응답 키는 trainer 다. 소속 센터는 02 의 헬스장 추가로 더한다
        $response->assertJsonMissingPath('data.user')
            ->assertJsonPath('data.trainer.id', $trainer->id)
            ->assertJsonPath('data.trainer.trainer_code', $trainer->trainer_code)
            ->assertJsonPath('data.trainer.contact', self::CONTACT)
            ->assertJsonPath('data.trainer.center', null);

        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($response->json('data.token')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_가입은_휴대폰_인증을_마쳐야_한다()
    {
        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertFalse(Trainer::withTrashed()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_가입된_휴대폰_번호로는_트레이너로_가입할_수_없다()
    {
        // 트레이너 표 안에서는 휴대폰 하나에 계정 하나다
        Trainer::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 가입된 휴대폰 번호입니다.');

        $this->assertEquals(1, Trainer::query()->where('contact', self::CONTACT)->count());
        $this->assertTrue(ContactVerification::isVerified(Trainer::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_계정과_같은_번호로도_트레이너로_가입할_수_있다()
    {
        // 회원 계정(users)과 트레이너 계정(trainers)은 휴대폰 중복을 따로 본다
        $user = User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-up', $this->form)->assertStatus(200);

        $trainer = Trainer::query()->where('contact', self::CONTACT)->sole();
        $this->assertNotSoftDeleted($user);

        // 두 계정은 서로의 앱에 그대로 로그인한다
        $this->forgetLogin()->verifyContact(self::CONTACT, Trainer::class);
        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])->assertStatus(200)->assertJsonPath('data.trainer.id', $trainer->id);

        $this->forgetLogin()->verifyContact(self::CONTACT);
        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])->assertStatus(200)->assertJsonPath('data.user.id', $user->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일_안에는_같은_번호로_트레이너로_가입할_수_없다()
    {
        Trainer::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '탈퇴 후 7일 이내에는 재가입이 불가합니다.');

        $this->assertFalse(Trainer::query()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일이_지나면_같은_번호로_트레이너로_다시_가입할_수_있다()
    {
        $oldAccount = Trainer::factory()->withdrawn(8)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $response = $this->json('post', '/api/trainer/sign-up', $this->form)->assertStatus(200);

        $this->assertNotEquals($oldAccount->id, $response->json('data.trainer.id'));
        $this->assertEquals(1, Trainer::query()->where('contact', self::CONTACT)->count());
        $this->assertTrue($oldAccount->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원앱에서_받은_인증으로는_트레이너로_가입하거나_로그인할_수_없다()
    {
        // 같은 번호의 회원앱 인증이 남아 있어도 트레이너앱 인증이 없으면 막는다 (ContactVerification account_type)
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertFalse(Trainer::query()->where('contact', self::CONTACT)->exists());

        Trainer::factory()->create(['contact' => self::CONTACT]);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.')
            ->assertJsonMissingPath('data.token');

        // 회원앱 인증은 소비되지 않고 남는다
        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너앱에서_받은_인증으로는_회원앱에_로그인할_수_없다()
    {
        User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.')
            ->assertJsonMissingPath('data.token');

        $this->assertTrue(ContactVerification::isVerified(Trainer::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_코드는_헷갈리는_글자_없이_겹치지_않게_만든다()
    {
        Trainer::factory()->create(['trainer_code' => 'MS941'])->delete();

        // 생성 함수가 지워진 트레이너의 코드를 먼저 낸다
        $codes = ['MS941', 'CD567'];
        StringUtils::createCodesUsing(function () use (&$codes) {
            return array_shift($codes);
        });

        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(200)
            ->assertJsonPath('data.trainer.trainer_code', 'CD567');

        $trainerCode = Trainer::query()->where('contact', self::CONTACT)->value('trainer_code');
        $this->assertEquals('CD567', $trainerCode);
        $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{5}$/', $trainerCode);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_트레이너_코드를_동시에_골라도_새_코드로_다시_저장한다()
    {
        $codes = ['AB234', 'CD567'];
        StringUtils::createCodesUsing(function () use (&$codes) {
            return array_shift($codes);
        });

        // 이 요청이 겹치지 않는 코드를 고른 뒤 저장하기 직전에 다른 가입이 같은 코드를 먼저 저장한 순간을 만든다
        $isTakenByOther = false;
        Trainer::creating(function (Trainer $trainer) use (&$isTakenByOther) {
            if ($isTakenByOther) {
                return;
            }

            $isTakenByOther = true;

            DB::table('trainers')->insert([
                'name' => '다른 트레이너',
                'contact' => '01099998888',
                'gender' => Gender::FEMALE,
                'trainer_code' => $trainer->trainer_code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->verifyContact(self::CONTACT, Trainer::class);

        // unique 제약에 걸려 500 으로 끝나지 않고 새 코드로 다시 저장한다
        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(200)
            ->assertJsonPath('data.trainer.trainer_code', 'CD567');

        $this->assertTrue($isTakenByOther);
        $this->assertEquals('CD567', Trainer::query()->where('contact', self::CONTACT)->value('trainer_code'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_휴대폰_인증으로_로그인할_수_있다()
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['contact' => self::CONTACT, 'center_id' => $center->id]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $response = $this->json('post', '/api/trainer/sign-in', ['contact' => '010-1234-5678'])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'signed_in')
            ->assertJsonPath('data.trainer.id', $trainer->id)
            ->assertJsonPath('data.trainer.trainer_code', $trainer->trainer_code)
            ->assertJsonPath('data.trainer.center.id', $center->id);

        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());

        $token = $response->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($token));

        // 트레이너 토큰은 trainer 가드 토큰이라 트레이너 내 정보에서 통하고 회원 내 정보(api 가드)에서는 통하지 않는다
        $this->forgetLogin()
            ->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $trainer->id);

        $this->forgetLogin()
            ->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_로그인은_휴대폰_인증을_마쳐야_한다()
    {
        Trainer::factory()->create(['contact' => self::CONTACT]);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.')
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 가입하지_않은_번호로_트레이너_로그인하면_가입_정보_없음을_돌려준다()
    {
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');

        // 7일이 지난 탈퇴 계정은 찾지 않는다
        Trainer::factory()->withdrawn(8)->create(['contact' => self::CONTACT]);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered');

        $this->assertTrue(ContactVerification::isVerified(Trainer::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_계정만_있는_번호로_트레이너앱에_로그인하면_가입_정보_없음을_돌려준다()
    {
        // 회원 계정은 트레이너 표에 없어 회원앱으로 보내지 않고 트레이너 가입으로 이어지게 한다 (같은 번호로 트레이너 가입을 할 수 있다)
        User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');

        $this->assertTrue(ContactVerification::isVerified(Trainer::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_계정만_있는_번호로_트레이너앱에_로그인하면_가입_정보_없음을_돌려준다()
    {
        Owner::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_로그아웃할_수_있다()
    {
        $trainer = Trainer::factory()->create();
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)];

        $this->json('post', '/api/trainer/logout', [], $headers)->assertStatus(200);

        // 로그아웃한 토큰은 무효화되어(JWT blacklist) 다시 쓸 수 없다
        $this->forgetLogin()
            ->json('get', '/api/trainer/trainers/me', [], $headers)
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        // 회원 로그아웃(api 가드)으로는 트레이너 토큰을 무효화하지 못한다
        $otherHeaders = ['Authorization' => 'Bearer ' . JWTAuth::fromUser(Trainer::factory()->create())];

        $this->forgetLogin()->json('post', '/api/logout', [], $otherHeaders)->assertStatus(401);
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], $otherHeaders)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_만료_전_토큰으로_새_30일_토큰을_받아_처음_로그인하고_30일이_지나도_쓸_수_있다()
    {
        $trainer = Trainer::factory()->create();
        $token = JWTAuth::fromUser($trainer);

        $this->travel(29)->days();
        $renewedToken = $this->forgetLogin()
            ->json('post', '/api/trainer/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($renewedToken));

        // 새 토큰은 재발급한 때부터 30일이다. 예전 토큰은 처음 로그인하고 30일이 지났다 (재발급 때 무효화한 것은 아래 60초 테스트가 본다)
        $this->travel(2)->days();
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200)->assertJsonPath('data.id', $trainer->id);
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토큰을_재발급하면_예전_트레이너_토큰은_60초_뒤부터_쓸_수_없다()
    {
        // 재발급하는 동안 같이 나간 요청이 401 이 되지 않게 예전 토큰은 60초 동안 더 받는다 (Constants::RENEWED_TOKEN_GRACE_SECONDS, 정해야할것 01-M)
        $trainer = Trainer::factory()->create();
        $token = JWTAuth::fromUser($trainer);

        $renewedToken = $this->forgetLogin()
            ->json('post', '/api/trainer/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->json('data.token');

        $this->travel(59)->seconds();
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(200)->assertJsonPath('data.id', $trainer->id);

        // 60초가 지나면 예전 토큰은 401 이고, 복사해 둔 예전 토큰으로 다시 재발급할 수도 없다. 새 토큰은 그대로 쓴다
        $this->travel(2)->seconds();
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->forgetLogin()->json('post', '/api/trainer/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonMissingPath('data.token');
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200)->assertJsonPath('data.id', $trainer->id);

        // 60초 유예는 재발급에만 둔다. 로그아웃한 토큰은 바로 끊긴다
        $this->forgetLogin()->json('post', '/api/trainer/logout', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200);
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => "Bearer {$renewedToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 만료된_트레이너_토큰이나_회원_토큰으로는_트레이너_토큰을_재발급할_수_없다()
    {
        $token = JWTAuth::fromUser(Trainer::factory()->create());
        $userToken = JWTAuth::fromUser(User::factory()->create());

        $this->forgetLogin()->json('post', '/api/trainer/renew-token', [], ['Authorization' => "Bearer {$userToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE)
            ->assertJsonMissingPath('data.token');

        $this->travel(30 * 24 * 60 + 1)->minutes();
        $this->forgetLogin()->json('post', '/api/trainer/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE)
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_앱에서_탈퇴할_수_있다()
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['contact' => self::CONTACT, 'center_id' => $center->id]);
        $centerTrainer = CenterTrainer::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        $pushToken = PushToken::factory()->for($trainer, 'account')->create();
        // 탈퇴에 쓴 토큰과 다른 기기에 남은 토큰
        $withdrawToken = JWTAuth::fromUser($trainer);
        $otherDeviceToken = JWTAuth::fromUser($trainer);

        $this->forgetLogin()->json('delete', '/api/trainer/trainers', [], ['Authorization' => 'Bearer ' . $withdrawToken])->assertStatus(200);

        // 관리자 탈퇴 처리와 같이 soft delete 만 한다. 기기 토큰은 지워 푸시가 가지 않고, 소속은 그대로 남는다 (정해야할것 16-10)
        $this->assertSoftDeleted($trainer);
        $this->assertModelMissing($pushToken);
        $this->assertEquals(CenterTrainerStatus::ACTIVE, $centerTrainer->fresh()->status);

        // 탈퇴에 쓴 토큰은 blacklist 로, 다른 기기 토큰은 지운 계정이라 막힌다
        foreach ([$withdrawToken, $otherDeviceToken] as $token) {
            $this->forgetLogin()
                ->json('get', '/api/trainer/trainers/me', [], ['Authorization' => 'Bearer ' . $token])
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }

        // 7일 안에는 같은 번호로 로그인하면 복구를 묻고, 7일 안에는 다시 가입할 수 없다
        $this->forgetLogin()->verifyContact(self::CONTACT, Trainer::class);
        $this->json('post', '/api/trainer/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn');
        $this->json('post', '/api/trainer/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '탈퇴 후 7일 이내에는 재가입이 불가합니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_토큰으로는_트레이너_탈퇴_API를_쓸_수_없다()
    {
        // 트레이너 토큰만 trainer 가드에서 통한다. 같은 id 의 회원 토큰으로 불러도 그 id 의 트레이너 계정이 지워지지 않는다 (토큰에 모델이 적혀 있다, lock_subject)
        $trainer = Trainer::factory()->create();
        $this->assertEquals($trainer->id, $this->user->id);

        $this->forgetLogin()
            ->json('delete', '/api/trainer/trainers', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->user)])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertNotSoftDeleted($trainer);
        $this->assertNotSoftDeleted($this->user);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_정보를_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['center_id' => $center->id, 'marketing_agreed_at' => '2026-11-01 10:00:00']);

        $this->actingAs($trainer)
            ->json('get', '/api/trainer/trainers/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $trainer->id)
            ->assertJsonPath('data.name', $trainer->name)
            ->assertJsonPath('data.contact', $trainer->contact)
            ->assertJsonPath('data.gender', $trainer->gender)
            ->assertJsonPath('data.trainer_code', $trainer->trainer_code)
            ->assertJsonPath('data.marketing_agreed_at', '2026-11-01 10:00:00')
            ->assertJsonPath('data.center.id', $center->id)
            // 트레이너는 회원의 닉네임이 없다. 역할 칸은 어느 계정에도 없다
            ->assertJsonMissingPath('data.role')
            ->assertJsonMissingPath('data.nickname');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_id의_회원_토큰으로는_트레이너_API를_쓸_수_없다()
    {
        // 두 가드가 같은 비밀키를 써도 토큰에 모델이 적혀 있어(lock_subject) id 가 같은 다른 계정으로 읽히지 않는다
        $trainer = Trainer::factory()->create();
        $this->assertEquals([$trainer->id, $trainer->id], [$this->user->id, $this->admin->id]);

        foreach ([$this->user, $this->admin] as $account) {
            $this->forgetLogin()
                ->json('get', '/api/trainer/trainers/me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }

        // 트레이너 토큰도 같은 id 의 회원으로 읽히지 않는다
        $this->forgetLogin()
            ->json('get', '/api/users/me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)])
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_트레이너로_가입할_수_없다()
    {
        // 휴대폰은 숫자 10 ~ 11자리다. "0" 은 extractNumber 가 null 로 바꿔 500 이 났다
        foreach (UserAuthTest::INVALID_CONTACTS as $contact) {
            $this->json('post', '/api/trainer/sign-up', [...$this->form, 'contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '연락처 형식이 올바르지 않습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_트레이너_로그인할_수_없다()
    {
        foreach (UserAuthTest::INVALID_CONTACTS as $contact) {
            $this->json('post', '/api/trainer/sign-in', ['contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '연락처 형식이 올바르지 않습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_트레이너는_7일_안에_복구하고_퇴사한_소속과_예전_토큰은_되살아나지_않는다()
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['contact' => self::CONTACT, 'center_id' => $center->id]);
        $retired = CenterTrainer::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::RESIGNED]);
        $oldToken = JWTAuth::fromUser($trainer);

        $this->forgetLogin()->json('delete', '/api/trainer/trainers', ['withdraw_reason' => 'PRIVACY'], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($trainer)])->assertStatus(200);
        $this->assertSame('PRIVACY', $trainer->fresh()->withdraw_reason);

        $this->travel(6)->days();
        $this->forgetLogin()->verifyContact(self::CONTACT, Trainer::class);
        $token = $this->json('post', '/api/trainer/sign-in/restore', ['contact' => self::CONTACT])->assertStatus(200)->json('data.token');

        $this->assertNull($trainer->fresh()->withdraw_reason);
        $this->assertEquals(CenterTrainerStatus::RESIGNED, $retired->fresh()->status);
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => 'Bearer ' . $token])->assertStatus(200);
        $this->forgetLogin()->json('get', '/api/trainer/trainers/me', [], ['Authorization' => 'Bearer ' . $oldToken])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하고_7일이_지나면_트레이너_계정을_복구할_수_없고_사유도_지운다()
    {
        $trainer = Trainer::factory()->withdrawn(8)->create(['contact' => self::CONTACT, 'withdraw_reason' => 'ETC']);
        $this->verifyContact(self::CONTACT, Trainer::class);

        $this->json('post', '/api/trainer/sign-in/restore', ['contact' => self::CONTACT])->assertStatus(403);

        $this->artisan('accounts:erase-withdrawn')->assertSuccessful();
        $this->assertNull(Trainer::withTrashed()->find($trainer->id)->withdraw_reason);
    }
}
