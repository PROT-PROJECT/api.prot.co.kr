<?php

namespace Tests\Feature;

use App\Enums\WithdrawReason;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\ContactVerification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 01 가입과 로그인: 회원 가입, 로그인, 탈퇴 계정 복구 (휴대폰 인증)
 */
class UserAuthTest extends BaseTestCase
{
    const CONTACT = '01012345678';

    /*
     * 휴대폰이 아닌 값. 휴대폰은 숫자 10 ~ 11자리다 (하이픈은 섞여도 된다).
     * "0" 은 숫자, 하이픈 규칙을 통과한 뒤 extractNumber 가 null 로 바꿔 isVerified(string) 에서 500 이 났다
     */
    const INVALID_CONTACTS = ['0', '010-1234', '010123456789'];

    protected function setUp(): void
    {
        parent::setUp();

        // 가입, 로그인은 로그인하지 않은 사람이 한다
        $this->logout();

        $this->form = [
            'name' => '이지훈',
            'contact' => '010-1234-5678',
            'agrees' => ['age' => 1, 'terms' => 1, 'privacy' => 1, 'marketing' => 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_휴대폰_인증을_마치고_회원으로_가입할_수_있다()
    {
        $this->verifyContact(self::CONTACT);

        $response = $this->json('post', '/api/sign-up', $this->form)->assertStatus(200);

        $user = User::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertEquals('이지훈', $user->name);
        $this->assertNull($user->center_id);
        $this->assertNull($user->nickname);
        $this->assertNotNull($user->terms_agreed_at);
        $this->assertNotNull($user->marketing_agreed_at);

        $response->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.contact', self::CONTACT)
            ->assertJsonPath('data.user.center', null);

        // 가입에 쓴 인증은 지워진다
        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());

        $token = $response->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($token));

        $this->forgetLogin()
            ->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_가입은_휴대폰_인증을_마쳐야_한다()
    {
        // 인증번호를 받기만 하고 확인하지 않았다
        ContactVerification::factory()->create(['contact' => self::CONTACT]);

        $this->json('post', '/api/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertFalse(User::withTrashed()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_가입은_필수_약관에_모두_동의해야_한다()
    {
        $this->verifyContact(self::CONTACT);

        foreach (['age', 'terms', 'privacy'] as $agree) {
            $form = $this->form;

            unset($form['agrees'][$agree]);
            $this->json('post', '/api/sign-up', $form)->assertStatus(422)->assertJsonValidationErrors("agrees.{$agree}");

            $form['agrees'][$agree] = 0;
            $this->json('post', '/api/sign-up', $form)->assertStatus(422)->assertJsonValidationErrors("agrees.{$agree}");
        }

        $this->assertFalse(User::query()->where('contact', self::CONTACT)->exists());
        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마케팅_동의를_하지_않으면_마케팅_동의_시각이_비어_있다()
    {
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-up', [...$this->form, 'agrees' => [...$this->form['agrees'], 'marketing' => 0]])
            ->assertStatus(200)
            ->assertJsonPath('data.user.marketing_agreed_at', null);

        $user = User::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertNull($user->marketing_agreed_at);
        $this->assertNotNull($user->terms_agreed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_가입된_휴대폰_번호로는_회원_가입할_수_없다()
    {
        User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 가입된 휴대폰 번호입니다.');

        $this->assertEquals(1, User::query()->where('contact', self::CONTACT)->count());

        // 거절된 요청은 인증을 소비하지 않는다
        $this->assertTrue(ContactVerification::query()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너나_대표의_휴대폰_번호로도_회원_가입할_수_있다()
    {
        // 트레이너 계정(trainers), 대표 계정(owners)의 번호로도 회원 가입할 수 있다. 같은 번호로 회원 계정과 트레이너, 대표 계정을 따로 가진다
        $owner = Owner::factory()->create(['contact' => '01033334444']);
        $trainer = Trainer::factory()->create(['contact' => '01011112222']);

        foreach ([$owner, $trainer] as $account) {
            $this->forgetLogin()->verifyContact($account->contact);

            $this->json('post', '/api/sign-up', [...$this->form, 'contact' => $account->contact])
                ->assertStatus(200)
                ->assertJsonPath('data.user.contact', $account->contact);

            $this->assertEquals(1, User::query()->where('contact', $account->contact)->count());
            $this->assertNotSoftDeleted($account);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일_안에는_같은_번호로_회원_가입할_수_없다()
    {
        User::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '탈퇴 후 7일 이내에는 재가입이 불가합니다.');

        $this->assertFalse(User::query()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일이_지나면_같은_번호로_새로_가입할_수_있다()
    {
        $oldAccount = User::factory()->withdrawn(8)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $response = $this->json('post', '/api/sign-up', $this->form)->assertStatus(200);

        $this->assertNotEquals($oldAccount->id, $response->json('data.user.id'));
        $this->assertEquals(1, User::query()->where('contact', self::CONTACT)->count());

        // 예전 계정은 지운 채로 남고 새 계정과 이어지지 않는다
        $this->assertTrue($oldAccount->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_번호로_동시에_가입하면_한_계정만_생긴다()
    {
        $this->verifyContact(self::CONTACT);

        /*
         * 두 요청이 모두 같은 휴대폰 계정 확인을 통과하고, 앞 요청이 먼저 인증을 소비해 계정을 만든 순간을 만든다.
         * 이 요청이 계정 확인 조회를 보낸 직후 앞 요청이 끝난 것으로 둔다. 뒤 요청은 소비할 인증이 없어 계정을 만들지 않는다.
         * 두 요청이 consume 의 lockForUpdate 에서 줄을 서는 것은 SQLite 에서 재현되지 않아 MySQL 에서 같은 번호로 두 요청을 동시에 보내 확인한다
         */
        $isOtherRequestDone = false;
        DB::listen(function (QueryExecuted $query) use (&$isOtherRequestDone) {
            if ($isOtherRequestDone || !Str::contains($query->sql, ['"users"', '`users`']) || !in_array(self::CONTACT, $query->bindings, true)) {
                return;
            }

            $isOtherRequestDone = true;

            DB::transaction(function () {
                ContactVerification::consume(User::class, self::CONTACT);
                User::factory()->create(['contact' => self::CONTACT]);
            });
        });

        $this->json('post', '/api/sign-up', $this->form)
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertTrue($isOtherRequestDone);
        $this->assertEquals(1, User::query()->where('contact', self::CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_휴대폰_인증으로_로그인할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['contact' => self::CONTACT, 'center_id' => $center->id]);
        $this->verifyContact(self::CONTACT);

        $response = $this->json('post', '/api/sign-in', ['contact' => '010-1234-5678'])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'signed_in')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.center.id', $center->id);

        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());

        $token = $response->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($token));

        // actingAs 가 아니라 실제 토큰 해석 경로를 타게 한다
        $this->forgetLogin()
            ->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_로그인_토큰은_30일_동안_쓸_수_있다()
    {
        $user = User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $token = $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])->assertStatus(200)->json('data.token');
        $this->assertEquals(30 * 24 * 60, $this->getTokenTtlMinutes($token));

        $this->travel(30 * 24 * 60 - 1)->minutes();
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(200)->assertJsonPath('data.id', $user->id);

        $this->travel(2)->minutes();
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_만료_전_토큰으로_새_30일_토큰을_받아_처음_로그인하고_30일이_지나도_쓸_수_있다()
    {
        $user = User::factory()->create();
        $token = JWTAuth::fromUser($user);

        $this->travel(29)->days();
        $renewedToken = $this->forgetLogin()
            ->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($renewedToken));

        // 새 토큰은 재발급한 때부터 30일이다. 예전 토큰은 처음 로그인하고 30일이 지났다 (재발급 때 무효화한 것은 아래 60초 테스트가 본다)
        $this->travel(2)->days();
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200)->assertJsonPath('data.id', $user->id);
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토큰을_재발급하면_예전_회원_토큰은_60초_뒤부터_쓸_수_없다()
    {
        // 재발급하는 동안 같이 나간 요청이 401 이 되지 않게 예전 토큰은 60초 동안 더 받는다 (Constants::RENEWED_TOKEN_GRACE_SECONDS, 정해야할것 01-M)
        $user = User::factory()->create();
        $token = JWTAuth::fromUser($user);

        $renewedToken = $this->forgetLogin()
            ->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->json('data.token');

        $this->travel(59)->seconds();
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(200)->assertJsonPath('data.id', $user->id);

        // 60초가 지나면 예전 토큰은 401 이고, 복사해 둔 예전 토큰으로 다시 재발급할 수도 없다. 새 토큰은 그대로 쓴다
        $this->travel(2)->seconds();
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->forgetLogin()->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonMissingPath('data.token');
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200)->assertJsonPath('data.id', $user->id);

        // 60초 유예는 재발급에만 둔다. 로그아웃한 토큰은 바로 끊긴다
        $this->forgetLogin()->json('post', '/api/logout', [], ['Authorization' => "Bearer {$renewedToken}"])->assertStatus(200);
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$renewedToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 만료된_회원_토큰이나_트레이너_토큰으로는_회원_토큰을_재발급할_수_없다()
    {
        $token = JWTAuth::fromUser(User::factory()->create());
        $trainerToken = JWTAuth::fromUser(Trainer::factory()->create());

        $this->forgetLogin()->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$trainerToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE)
            ->assertJsonMissingPath('data.token');

        $this->travel(30 * 24 * 60 + 1)->minutes();
        $this->forgetLogin()->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE)
            ->assertJsonMissingPath('data.token');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증하지_않은_번호로는_로그인_결과를_받을_수_없다()
    {
        User::factory()->create(['contact' => self::CONTACT]);

        $registered = $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $unregistered = $this->json('post', '/api/sign-in', ['contact' => '01099998888'])->assertStatus(403);

        // 가입한 번호든 아니든 같은 응답이라 가입 여부가 드러나지 않는다
        $this->assertEquals($registered->json(), $unregistered->json());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 가입하지_않은_번호로_로그인하면_가입_정보_없음을_돌려준다()
    {
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');

        // 인증을 소비하지 않아 같은 인증으로 바로 가입한다
        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));

        $this->json('post', '/api/sign-up', $this->form)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일_안의_번호로_로그인하면_탈퇴한_계정을_돌려준다()
    {
        $withdrawn = User::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $deletedAt = Carbon::parse($withdrawn->fresh()->deleted_at);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn')
            ->assertJsonPath('data.deleted_at', $deletedAt->toDateTimeString())
            ->assertJsonPath('data.restorable_until', $deletedAt->copy()->addDays(7)->toDateTimeString())
            ->assertJsonMissingPath('data.token');

        // 이어서 복구에 쓴다
        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_계정으로_로그인하면_계정복구_모달_카드에_그릴_닉네임과_가입일과_지금_센터_이름을_돌려준다()
    {
        // 계정복구 모달 카드는 닉네임을 굵게 쓰고 아래에 가입일과 지금 센터 이름을 쓴다 (Figma 1:15517)
        $center = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $createdAt = now()->subMonths(2)->startOfSecond();
        User::factory()->withdrawn(3)->create([
            'name' => '이지훈',
            'nickname' => '지훈',
            'contact' => self::CONTACT,
            'center_id' => $center->id,
            'created_at' => $createdAt,
        ]);
        $this->verifyContact(self::CONTACT);

        // 인증을 마친 번호의 본인 계정이지만 연락처는 싣지 않는다
        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn')
            ->assertJsonPath('data.withdrawn_user', [
                'name' => '이지훈',
                'nickname' => '지훈',
                'created_at' => $createdAt->toDateTimeString(),
                'center_name' => '스트롱핏 강남점',
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 닉네임과_지금_센터가_없는_탈퇴한_계정은_카드의_닉네임과_센터_이름이_비어_있다()
    {
        User::factory()->withdrawn(3)->create(['name' => '이지훈', 'nickname' => null, 'contact' => self::CONTACT, 'center_id' => null]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn')
            ->assertJsonPath('data.withdrawn_user.name', '이지훈')
            ->assertJsonPath('data.withdrawn_user.nickname', null)
            ->assertJsonPath('data.withdrawn_user.center_name', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터가_지워진_탈퇴한_계정도_카드에_센터_이름을_돌려준다()
    {
        $center = Center::factory()->create(['name' => '스트롱핏 강남점']);
        User::factory()->withdrawn(3)->create(['contact' => self::CONTACT, 'center_id' => $center->id]);
        $center->delete();
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.withdrawn_user.center_name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일이_지난_번호로_로그인하면_가입_정보_없음을_돌려준다()
    {
        User::factory()->withdrawn(8)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_계정만_있는_번호로_회원앱에_로그인하면_가입_정보_없음을_돌려준다()
    {
        // 트레이너 계정은 users 에 없어 회원앱에서는 가입 정보 없음이다. 같은 인증으로 회원 가입을 이어 한다
        Trainer::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');

        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_계정만_있는_번호로_회원앱에_로그인하면_가입_정보_없음을_돌려준다()
    {
        // 대표 계정은 owners 에 있어 회원앱 로그인(users)에서 찾지 않는다. 인증은 소비하지 않아 같은 인증으로 바로 가입한다
        Owner::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered')
            ->assertJsonMissingPath('data.token');

        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_웹에서_받은_인증으로는_회원앱에_가입하거나_로그인할_수_없다()
    {
        // 같은 번호여도 대표 웹 인증(owner)은 회원앱 인증(user)과 따로라 회원앱의 인증을 마친 것이 되지 않는다
        User::factory()->create(['contact' => '01033334444']);

        foreach (['/api/sign-up' => [...$this->form, 'contact' => self::CONTACT], '/api/sign-in' => ['contact' => '01033334444']] as $uri => $data) {
            $this->verifyContact($data['contact'], Owner::class);

            $this->json('post', $uri, $data)
                ->assertStatus(403)
                ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

            $this->assertTrue(ContactVerification::isVerified(Owner::class, $data['contact']));
        }

        $this->assertFalse(User::query()->where('contact', self::CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴_후_7일_안에_계정을_복구할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->withdrawn(3)->create([
            'contact' => self::CONTACT,
            'center_id' => $center->id,
            'nickname' => '지훈',
            'withdraw_reason' => WithdrawReason::PRICE,
        ]);
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $user->id]);
        $this->verifyContact(self::CONTACT);

        $response = $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.center.id', $center->id);

        $user->refresh();
        $this->assertNull($user->deleted_at);
        $this->assertNull($user->withdraw_reason);
        $this->assertEquals('지훈', $user->nickname);
        $this->assertEquals($center->id, $user->center_id);

        // 탈퇴 전 명부 행이 그대로 이어져 있다
        $this->assertEquals($user->id, $centerUser->fresh()->user_id);

        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($response->json('data.token')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 계정_복구는_휴대폰_인증을_마쳐야_한다()
    {
        $user = User::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertTrue($user->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일이_지난_계정은_복구할_수_없다()
    {
        $user = User::factory()->withdrawn(8)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '복구할 수 있는 계정이 없습니다.');

        $this->assertTrue($user->fresh()->trashed());
        $this->assertTrue(ContactVerification::isVerified(User::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하지_않은_번호로는_복구할_수_없다()
    {
        User::factory()->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '복구할 수 있는 계정이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_트레이너_계정은_회원앱에서_복구할_수_없다()
    {
        // 트레이너 계정 복구 화면이 없다
        $trainer = Trainer::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '복구할 수 있는 계정이 없습니다.');

        $this->assertTrue($trainer->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_정확히_7일이_되면_가입_정보_없음을_돌려주고_복구할_수_없다()
    {
        $this->freezeSecond();

        // 복구 기한(restorable_until)이 지금이다. 그 시각부터는 복구할 수 없고 같은 번호로 새로 가입한다
        $withdrawn = User::factory()->create(['contact' => self::CONTACT, 'deleted_at' => now()->subDays(7)]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'not_registered');

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(403)
            ->assertJsonPath('message', '복구할 수 있는 계정이 없습니다.');

        $this->assertTrue($withdrawn->fresh()->trashed());

        $this->json('post', '/api/sign-up', $this->form)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일에서_1초_모자라면_탈퇴한_계정을_돌려주고_복구할_수_있다()
    {
        $this->freezeSecond();

        $withdrawn = User::factory()->create(['contact' => self::CONTACT, 'deleted_at' => now()->subDays(7)->addSecond()]);
        $this->verifyContact(self::CONTACT);

        $this->json('post', '/api/sign-in', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn')
            ->assertJsonPath('data.restorable_until', now()->addSecond()->toDateTimeString());

        $this->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])
            ->assertStatus(200)
            ->assertJsonPath('data.user.id', $withdrawn->id);

        $this->assertNull($withdrawn->fresh()->deleted_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_회원_가입할_수_없다()
    {
        foreach (self::INVALID_CONTACTS as $contact) {
            $this->json('post', '/api/sign-up', [...$this->form, 'contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '연락처 형식이 올바르지 않습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_회원_로그인할_수_없다()
    {
        foreach (self::INVALID_CONTACTS as $contact) {
            $this->json('post', '/api/sign-in', ['contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '연락처 형식이 올바르지 않습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_계정을_복구할_수_없다()
    {
        foreach (self::INVALID_CONTACTS as $contact) {
            $this->json('post', '/api/sign-in/restore', ['contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '연락처 형식이 올바르지 않습니다.');
        }
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 계정을_복구해도_탈퇴_전에_받은_토큰은_쓸_수_없다()
    {
        $user = User::factory()->create(['contact' => self::CONTACT]);
        $oldToken = JWTAuth::fromUser($user);
        $user->withdraw(null);
        $this->travel(1)->minutes();
        $this->verifyContact(self::CONTACT);

        $token = $this->forgetLogin()->json('post', '/api/sign-in/restore', ['contact' => self::CONTACT])->assertStatus(200)->json('data.token');

        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$oldToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->forgetLogin()->json('post', '/api/renew-token', [], ['Authorization' => "Bearer {$oldToken}"])->assertStatus(401);
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => "Bearer {$token}"])->assertStatus(200)->assertJsonPath('data.id', $user->id);
    }
}
