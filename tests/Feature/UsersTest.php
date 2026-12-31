<?php

namespace Tests\Feature;

use App\Http\Resources\TrainerResource;
use App\Models\Center;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 로그아웃, 내 정보, 회원 닉네임, 관리자 회원, 트레이너, 대표 관리 (01 가입과 로그인). 관리자 로그인(이메일)은 AdminsTest 에 있다.
 * 트레이너, 대표의 로그아웃과 내 정보는 그 경로(/api/trainer/logout, /api/trainer/trainers/me, /api/owner/logout, /api/owner/owners/me)라
 * TrainerAuthTest, OwnerAuthTest 에도 있다
 */
class UsersTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 로그인 흐름 검증이라 비로그인 상태에서 시작한다
        $this->logout();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토큰_없이는_내_정보를_조회할_수_없다()
    {
        $this->json('get', '/api/users/me')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인한_사람은_로그아웃할_수_있다()
    {
        // 회원은 /api/logout, 트레이너는 /api/trainer/logout, 대표는 /api/owner/logout 이다
        $accounts = [
            ['/api/logout', '/api/users/me', User::factory()->create()],
            ['/api/trainer/logout', '/api/trainer/trainers/me', Trainer::factory()->create()],
            ['/api/owner/logout', '/api/owner/owners/me', Owner::factory()->create()],
        ];

        foreach ($accounts as [$logoutUri, $meUri, $account]) {
            $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)];

            $this->json('post', $logoutUri, [], $headers)->assertStatus(200);

            // 로그아웃한 토큰은 무효화되어(JWT blacklist) 다시 쓸 수 없다
            $this->forgetLogin()
                ->json('get', $meUri, [], $headers)
                ->assertStatus(401);

            $this->forgetLogin();
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_로그아웃할_수_없다()
    {
        // 회원 미들웨어(user)가 트레이너, 대표, 관리자 묶음과 같은 문구로 돌려준다
        $this->json('post', '/api/logout')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인한_사람은_내_정보를_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonPath('data.center.name', $center->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_역할을_조회할_수_있다()
    {
        /*
         * 역할은 계정 표와 가드로 나뉘어 role 칸이 없다. users 에는 회원만 있다.
         * 내 정보는 역할마다 경로가 다르고 그 역할의 계정만 나온다 (회원 /api/users/me, 트레이너 /api/trainer/trainers/me, 대표 /api/owner/owners/me)
         */
        $accounts = [
            '/api/users/me' => User::factory()->create(),
            '/api/trainer/trainers/me' => Trainer::factory()->create(),
            '/api/owner/owners/me' => Owner::factory()->create(),
        ];

        foreach ($accounts as $uri => $account) {
            $this->actingAs($account)
                ->json('get', $uri)
                ->assertStatus(200)
                ->assertJsonPath('data.id', $account->id)
                ->assertJsonMissingPath('data.role');

            foreach (array_diff(array_keys($accounts), [$uri]) as $otherUri) {
                $this->json('get', $otherUri)->assertStatus(401);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이름과_닉네임을_조회할_수_있다()
    {
        $user = User::factory()->create(['name' => '이지훈', 'nickname' => null]);

        // 닉네임을 정하지 않은 회원
        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.name', '이지훈')
            ->assertJsonPath('data.nickname', null);

        $user->update(['nickname' => '지훈']);

        $this->json('get', '/api/users/me')->assertJsonPath('data.nickname', '지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_휴대폰_번호를_조회할_수_있다()
    {
        $user = User::factory()->create(['contact' => '010-1234-5678']);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.contact', '01012345678');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_마케팅_동의_시각을_조회할_수_있다()
    {
        $agreed = User::factory()->create(['marketing_agreed_at' => '2026-11-01 10:00:00']);
        $notAgreed = User::factory()->create(['marketing_agreed_at' => null]);

        $this->actingAs($agreed)->json('get', '/api/users/me')->assertJsonPath('data.marketing_agreed_at', '2026-11-01 10:00:00');
        $this->actingAs($notAgreed)->json('get', '/api/users/me')->assertJsonPath('data.marketing_agreed_at', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_센터를_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.center_id', $center->id)
            ->assertJsonPath('data.center.id', $center->id);

        // 센터를 고르지 않은 회원
        $this->actingAs(User::factory()->create(['center_id' => null]))
            ->json('get', '/api/users/me')
            ->assertJsonPath('data.center_id', null)
            ->assertJsonPath('data.center', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원은_센터_가입_코드를_조회할_수_없다()
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['center_id' => $center->id]);

        $this->actingAs($user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonMissingPath('data.center.code')
            ->assertJsonMissingPath('data.center.business_number');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표와_id가_같은_회원은_그_대표_센터의_가입_코드를_조회할_수_없다()
    {
        // 회원(users)과 대표(owners)는 id 가 겹친다. 그 센터를 다니는 회원이 대표와 id 가 같아도 대표가 아니다 (CenterResource)
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $this->user->update(['center_id' => $center->id]);
        $this->assertEquals($owner->id, $this->user->id);

        $this->actingAs($this->user)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $center->id)
            ->assertJsonMissingPath('data.center.code')
            ->assertJsonMissingPath('data.center.business_number')
            ->assertJsonMissingPath('data.center.created_at');

        $centers = $this->json('get', '/api/centers')->assertStatus(200)->json('data');
        $listedCenter = collect($centers)->firstWhere('id', $center->id);
        $this->assertArrayNotHasKey('code', $listedCenter);
        $this->assertArrayNotHasKey('business_number', $listedCenter);

        $this->json('get', "/api/centers/{$center->id}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.code')
            ->assertJsonMissingPath('data.business_number');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표는_자기_센터_가입_코드를_조회할_수_있다()
    {
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $center->id]);

        $response = $this->actingAs($owner)
            ->json('get', '/api/owner/owners/me')
            ->assertStatus(200)
            ->assertJsonPath('data.center.code', $center->code)
            ->assertJsonPath('data.center.business_number', $center->business_number);

        // 코드 발급 완료 화면의 발급일
        $this->assertNotNull($response->json('data.center.created_at'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너_코드는_트레이너_본인만_조회할_수_있다()
    {
        $trainer = Trainer::factory()->create();

        $this->actingAs($trainer)
            ->json('get', '/api/trainer/trainers/me')
            ->assertJsonPath('data.trainer_code', $trainer->trainer_code);

        // 회원 계정에는 트레이너 코드가 없다
        $this->actingAs(User::factory()->create())
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonMissingPath('data.trainer_code');

        // 다른 행에 딸려 가는 트레이너는 본인이 아니면 코드가 없다. 같은 id 의 회원도 본인이 아니다 (TrainerResource)
        $this->assertEquals($trainer->id, $this->user->id);
        $this->actingAs($this->user);
        $this->assertArrayNotHasKey('trainer_code', TrainerResource::make($trainer)->resolve(Request::create('/api/trainers/' . $trainer->id)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_닉네임을_정할_수_있다()
    {
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)
            ->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.nickname', '지훈');

        $this->assertEquals('지훈', $user->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 닉네임은_20자를_넘을_수_없다()
    {
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)
            ->json('patch', '/api/users/me', ['nickname' => str_repeat('가', 21)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('nickname');

        $this->assertNull($user->fresh()->nickname);

        $this->json('patch', '/api/users/me', ['nickname' => str_repeat('가', 20)])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 닉네임에_줄바꿈이나_제어_문자는_넣을_수_없다()
    {
        $user = User::factory()->create(['nickname' => null]);

        foreach (["헬\n린이", "헬\t린이", "헬\u{202E}린이"] as $nickname) {
            $this->actingAs($user)
                ->json('patch', '/api/users/me', ['nickname' => $nickname])
                ->assertStatus(422)
                ->assertJsonValidationErrors('nickname');
        }

    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 닉네임은_한글_영문_숫자만_받는다()
    {
        $user = User::factory()->create(['nickname' => null]);

        foreach (['헬린이^^', '헬_린이', '헬-린이', '헬 린이', '헬린이👨‍👩‍👧', 'ㅎㄹㅇ', 'ㅋㅋ', '홍길동!', '길동.'] as $nickname) {
            $this->actingAs($user)
                ->json('patch', '/api/users/me', ['nickname' => $nickname])
                ->assertStatus(403)
                ->assertJsonPath('message', User::NICKNAME_CHARS_MESSAGE);
        }

        $this->json('patch', '/api/users/me', ['nickname' => '헬린이Pro7'])->assertStatus(200);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/users/{$user->id}", ['nickname' => '길 동'])
            ->assertStatus(403)
            ->assertJsonPath('message', User::NICKNAME_CHARS_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_회원이_쓰는_닉네임은_대소문자가_달라도_받지_않는다()
    {
        User::factory()->create(['nickname' => 'Benchking']);
        User::factory()->withdrawn(3)->create(['nickname' => '복구대기']);
        $user = User::factory()->create(['nickname' => null]);

        foreach (['benchKING', '복구대기'] as $nickname) {
            $this->actingAs($user)
                ->json('patch', '/api/users/me', ['nickname' => $nickname])
                ->assertStatus(403)
                ->assertJsonPath('message', User::NICKNAME_TAKEN_MESSAGE);
        }

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/users/{$user->id}", ['nickname' => 'benchking'])
            ->assertStatus(403)
            ->assertJsonPath('message', User::NICKNAME_TAKEN_MESSAGE);
        $this->assertNull($user->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 사칭하거나_욕설이_든_닉네임은_받지_않고_본인_성함은_받는다()
    {
        Trainer::factory()->create(['name' => '박코치']);
        $user = User::factory()->create(['name' => '이지훈', 'nickname' => null]);

        foreach (['관리자', '관1리1자', '프로티팀', 'Admin7', '강남점대표', '씨1발', 'PROT', '박코치', 'pushshit'] as $nickname) {
            $this->actingAs($user)
                ->json('patch', '/api/users/me', ['nickname' => $nickname])
                ->assertStatus(403)
                ->assertJsonPath('message', User::NICKNAME_BANNED_MESSAGE);
        }

        foreach (['프로틴', 'PushIt', '시발점', '이지훈'] as $nickname) {
            $this->json('patch', '/api/users/me', ['nickname' => $nickname])->assertStatus(200);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 유일_색인을_걸_때_겹친_닉네임은_뒤에_숫자를_붙인다()
    {
        $migration = require database_path('migrations/2027_01_16_100000_add_unique_nickname_to_users_table.php');
        $migration->down();
        $first = User::factory()->withdrawn(3)->create(['nickname' => 'Lifter']);
        $second = User::factory()->create(['nickname' => 'lifter']);
        $third = User::factory()->create(['nickname' => 'LIFTER']);
        User::factory()->create(['nickname' => 'LIFTER2']);
        $long = User::factory()->count(2)->create(['nickname' => str_repeat('가', 20)]);

        $migration->up();

        // 탈퇴하지 않은 가장 먼저 가입한 계정이 원래 닉네임을 갖는다
        $this->assertEquals(['Lifter4', 'lifter', 'LIFTER3'], [$first->fresh()->nickname, $second->fresh()->nickname, $third->fresh()->nickname]);
        $this->assertEquals([str_repeat('가', 20), str_repeat('가', 19) . '2'], $long->map(fn (User $user) => $user->fresh()->nickname)->all());

        // 색인까지 만들고 완료 기록 전에 끊겨 다시 실행해도 실패하지 않는다
        $migration->up();
        $this->assertEquals('lifter', $second->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 칭호_기준을_바꾸기_전에_경험치로_얻은_가장_높은_칭호를_남긴다()
    {
        $migration = require database_path('migrations/2027_02_02_200000_add_kept_title_to_users.php');
        $migration->down();
        $expected = [9 => null, 10 => 'STARTER', 29 => 'STARTER', 30 => 'HELLINI', 69 => 'HELLINI', 70 => 'NOVICE', 199 => 'NOVICE', 200 => 'INTERMEDIATE',
            499 => 'INTERMEDIATE', 500 => 'ADVANCED', 999 => 'ADVANCED', 1000 => 'MASTER', 1999 => 'MASTER', 2000 => 'HELLCHANG'];
        $ids = array_map(fn (int $xp) => User::factory()->create(['xp' => $xp])->id, array_combine(array_keys($expected), array_keys($expected)));

        $migration->up();

        $this->assertSame($expected, array_map(fn (int $id) => User::query()->findOrFail($id)->kept_title, $ids));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 없는_대상을_부르면_내부_이름_없이_404_를_준다()
    {
        $this->actingAs(User::factory()->create())
            ->json('get', '/api/lessons/999999')
            ->assertStatus(404)
            ->assertExactJson(['message' => '요청한 정보를 찾을 수 없습니다.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_닉네임_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 API 의 api 가드에서 통하지 않아 401 이다. 같은 id 의 회원 닉네임도 바뀌지 않는다
        $trainer = Trainer::factory()->create();
        $sameIdUser = User::query()->findOrFail($trainer->id);

        $this->actingAs($trainer)
            ->json('patch', '/api/users/me', ['nickname' => '민수'])
            ->assertStatus(401);

        $this->assertNotEquals('민수', $sameIdUser->fresh()->nickname);

        // 대표 토큰도 owner 가드라 401 이다
        $this->actingAs(Owner::factory()->create())
            ->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_처음_정하는_닉네임은_바꾼_시각을_남기지_않는다()
    {
        // 가입 직후 닉네임작성은 닉네임 수정이 아니라 바꾼 시각을 남기지 않는다. 그 뒤 바꾸면 바꾼 시각을 남긴다
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $user = User::factory()->create(['nickname' => null]);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '지훈'])->assertStatus(200);
        $this->assertNull($user->fresh()->nickname_changed_at);

        $this->json('patch', '/api/users/me', ['nickname' => '헬린이'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬린이');
        $this->assertEquals(['헬린이', '2026-05-13 10:00:00'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_닉네임을_바꾼_뒤_바로_다시_바꿀_수_있다()
    {
        // 닉네임 수정 주기 제한은 없다 (닉네임작성 '언제든 바꿀 수 있어요', 확정된 것 정책-2, 사용자 지시 12-05)
        $this->travelTo(Carbon::parse('2026-05-13 10:00:01'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '지훈'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '지훈');
        $this->assertEquals(['지훈', '2026-05-13 10:00:01'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);

        $this->travelTo(Carbon::parse('2026-05-13 10:00:02'));
        $this->json('patch', '/api/users/me', ['nickname' => '헬스왕'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬스왕');
        $this->assertEquals(['헬스왕', '2026-05-13 10:00:02'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_닉네임을_다시_보내면_바꾼_것으로_보지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($user)->json('patch', '/api/users/me', ['nickname' => '헬린이'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '헬린이');
        $this->assertEquals('2026-05-13 10:00:00', $user->fresh()->nickname_changed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에_닉네임을_다시_바꿀_수_있는_시각을_내려주지_않는다()
    {
        // 수정 주기 제한을 없애 다음에 바꿀 수 있는 시각(nickname_changeable_at)을 쓰는 화면이 없다
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => now()->format('Y-m-d H:i:s')]);

        $this->assertArrayNotHasKey('nickname_changeable_at', $this->actingAs($user)->json('get', '/api/users/me')->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_고친_닉네임은_회원이_바꾼_시각으로_남기지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-05-15 10:00:00'));
        $user = User::factory()->create(['nickname' => '헬린이', 'nickname_changed_at' => '2026-05-13 10:00:00']);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/users/{$user->id}", ['name' => $user->name, 'nickname' => '고친닉네임'])
            ->assertStatus(200)
            ->assertJsonPath('data.nickname', '고친닉네임');

        $this->assertEquals(['고친닉네임', '2026-05-13 10:00:00'], [$user->fresh()->nickname, $user->fresh()->nickname_changed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_목록을_역할로_걸러_조회할_수_있다()
    {
        // 역할마다 계정 표와 목록이 따로다. 회원은 /api/admin/users, 대표는 /api/admin/owners, 트레이너는 /api/admin/trainers 다
        $secondOwner = Owner::factory()->create(['name' => '나대표']);
        $firstOwner = Owner::factory()->create(['name' => '가대표']);
        $user = User::factory()->create(['name' => '다회원', 'nickname' => '검색대상닉네임', 'contact' => '01055663344']);

        $this->actingAs($this->admin, 'admin');

        $items = $this->json('get', '/api/admin/owners')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$firstOwner->id, $secondOwner->id], collect($items)->pluck('id')->all());

        // 회원 목록에는 대표가 없다 (setUp 의 회원 둘과 위 회원)
        $items = $this->json('get', '/api/admin/users')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$this->user->id, $this->other->id, $user->id], collect($items)->pluck('id')->all());

        // 허용된 컬럼으로 정렬한다
        $items = $this->json('get', '/api/admin/owners', ['order_by' => 'name', 'order_direction' => 'asc'])->json('data');
        $this->assertEquals([$firstOwner->id, $secondOwner->id], collect($items)->pluck('id')->all());
        $this->json('get', '/api/admin/users', ['order_by' => 'password'])->assertStatus(422);
        $this->json('get', '/api/admin/owners', ['order_by' => 'password'])->assertStatus(422);

        // 검색어는 닉네임과 휴대폰에서도 찾는다 (휴대폰은 하이픈을 섞어도 된다)
        foreach (['검색대상', '010-5566-3344'] as $word) {
            $items = $this->json('get', '/api/admin/users', ['word' => $word])->json('data');
            $this->assertEquals([$user->id], collect($items)->pluck('id')->all(), $word);
        }

        $center = Center::factory()->create();
        $centerUser = User::factory()->create(['center_id' => $center->id]);
        $items = $this->json('get', '/api/admin/users', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$centerUser->id], collect($items)->pluck('id')->all());

        $this->assertCount(2, $this->json('get', '/api/admin/users', ['per_page' => 2])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_상세를_조회할_수_있다()
    {
        $trainer = Trainer::factory()->create();
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $center->id]);

        $user = User::factory()->create(['center_id' => $center->id, 'marketing_agreed_at' => '2026-11-01 10:00:00']);

        $this->actingAs($this->admin, 'admin');

        // 회원은 관리자 회원 상세다. 관리자에게는 휴대폰과 마케팅 동의 시각을 넣는다
        $this->json('get', "/api/admin/users/{$user->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.contact', StringUtils::maskContact($user->contact))
            ->assertJsonPath('data.marketing_agreed_at', '2026-11-01 10:00:00')
            ->assertJsonPath('data.center.id', $center->id);

        // 관리자에게는 트레이너 코드와 센터 가입 코드를 모두 넣는다. 트레이너는 관리자 트레이너 상세다
        $this->json('get', "/api/admin/trainers/{$trainer->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $trainer->id)
            ->assertJsonPath('data.contact', $trainer->contact)
            ->assertJsonPath('data.trainer_code', $trainer->trainer_code);

        $this->json('get', "/api/admin/owners/{$owner->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.contact', $owner->contact)
            ->assertJsonPath('data.email', $owner->email)
            ->assertJsonPath('data.center.code', $center->code);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자_이름은_두고_닉네임만_고칠_수_있다()
    {
        $user = User::factory()->create(['name' => '이지훈', 'nickname' => '지훈', 'contact' => '01012345678']);

        // 휴대폰은 로그인 식별자라 보내도 바뀌지 않는다
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/users/{$user->id}", [
                'name' => '이지훈2',
                'nickname' => '헬린이',
                'contact' => '01099998888',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '이*훈')
            ->assertJsonPath('data.nickname', '헬린이');

        $user->refresh();
        $this->assertEquals('이지훈', $user->name);
        $this->assertEquals('헬린이', $user->nickname);
        $this->assertEquals('01012345678', $user->contact);

        $this->json('patch', "/api/admin/users/{$user->id}", ['nickname' => str_repeat('가', 21)])->assertStatus(422)->assertJsonValidationErrors('nickname');
        $this->assertEquals('헬린이', $user->fresh()->nickname);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_사용자를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnUsers = User::factory()->count(2)->create();
        $keptUser = User::factory()->create();

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/users', ['ids' => $withdrawnUsers->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnUsers->each(fn (User $user) => $this->assertSoftDeleted($user));
        $this->assertNotSoftDeleted($keptUser);

        // 지운 계정은 회원 로그인에서 7일 안이면 탈퇴한 계정으로 나온다
        $contact = $withdrawnUsers->first()->contact;
        $this->logout()->verifyContact($contact);

        $this->json('post', '/api/sign-in', ['contact' => $contact])
            ->assertStatus(200)
            ->assertJsonPath('data.result', 'withdrawn');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_아니면_사용자_목록을_조회할_수_없다()
    {
        // 관리자 토큰(admin 가드)이 아니면 401 이다. 프론트가 401 에 관리자 로그인 화면으로 보낸다 (AdminMiddleware)
        foreach ([User::factory()->create(), Owner::factory()->create(), Trainer::factory()->create()] as $account) {
            foreach (['/api/admin/users', '/api/admin/trainers', '/api/admin/owners'] as $uri) {
                $this->actingAs($account)
                    ->json('get', $uri)
                    ->assertStatus(401)
                    ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_목록을_걸러_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $secondTrainer = Trainer::factory()->create(['name' => '나트레이너', 'center_id' => $center->id]);
        $firstTrainer = Trainer::factory()->create(['name' => '가트레이너', 'contact' => '01055663344', 'trainer_code' => 'MS941']);
        User::factory()->create(['name' => '가회원']);

        $this->actingAs($this->admin, 'admin');

        // 회원 계정은 트레이너 목록에 없다
        $items = $this->json('get', '/api/admin/trainers')->assertStatus(200)->json('data');
        $this->assertEqualsCanonicalizing([$firstTrainer->id, $secondTrainer->id], collect($items)->pluck('id')->all());

        $items = $this->json('get', '/api/admin/trainers', ['order_by' => 'name', 'order_direction' => 'asc'])->json('data');
        $this->assertEquals([$firstTrainer->id, $secondTrainer->id], collect($items)->pluck('id')->all());
        $this->json('get', '/api/admin/trainers', ['order_by' => 'contact'])->assertStatus(422);

        // 검색어는 이름, 휴대폰(하이픈을 섞어도 된다), 트레이너 코드에서 찾는다
        foreach (['가트레이너', '010-5566-3344', 'MS941'] as $word) {
            $items = $this->json('get', '/api/admin/trainers', ['word' => $word])->json('data');
            $this->assertEquals([$firstTrainer->id], collect($items)->pluck('id')->all(), $word);
        }

        $items = $this->json('get', '/api/admin/trainers', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$secondTrainer->id], collect($items)->pluck('id')->all());

        $this->assertCount(1, $this->json('get', '/api/admin/trainers', ['per_page' => 1])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_이름을_고칠_수_있다()
    {
        $trainer = Trainer::factory()->create(['name' => '김민수', 'contact' => '01012345678', 'trainer_code' => 'MS941']);

        // 휴대폰과 트레이너 코드는 로그인과 회원 등록에 쓰는 값이라 보내도 바뀌지 않는다
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/trainers/{$trainer->id}", ['name' => '김민수2', 'contact' => '01099998888', 'trainer_code' => 'AB234'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '김민수2');

        $trainer->refresh();
        $this->assertEquals(['김민수2', '01012345678', 'MS941'], [$trainer->name, $trainer->contact, $trainer->trainer_code]);

        $this->json('patch', "/api/admin/trainers/{$trainer->id}", [])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnTrainers = Trainer::factory()->count(2)->create();
        $keptTrainer = Trainer::factory()->create();
        // 같은 id 의 회원은 지워지지 않는다
        $sameIdUser = User::query()->findOrFail($withdrawnTrainers->first()->id);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/trainers', ['ids' => $withdrawnTrainers->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnTrainers->each(fn (Trainer $trainer) => $this->assertSoftDeleted($trainer));
        $this->assertNotSoftDeleted($keptTrainer);
        $this->assertNotSoftDeleted($sameIdUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표_목록을_걸러_조회할_수_있다()
    {
        $center = Center::factory()->create();
        $secondOwner = Owner::factory()->create(['name' => '나대표', 'center_id' => $center->id]);
        $firstOwner = Owner::factory()->create(['name' => '가대표', 'contact' => '01055663344', 'email' => 'first-owner@naver.com']);
        User::factory()->create(['name' => '가회원']);

        $this->actingAs($this->admin, 'admin');

        // 검색어는 이름, 휴대폰(하이픈을 섞어도 된다), 이메일에서 찾는다. 회원 계정은 대표 목록에 없다
        foreach (['가대표', '010-5566-3344', 'first-owner'] as $word) {
            $items = $this->json('get', '/api/admin/owners', ['word' => $word])->assertStatus(200)->json('data');
            $this->assertEquals([$firstOwner->id], collect($items)->pluck('id')->all(), $word);
        }
        $this->assertCount(0, $this->json('get', '/api/admin/owners', ['word' => '가회원'])->json('data'));

        $items = $this->json('get', '/api/admin/owners', ['center_id' => $center->id])->json('data');
        $this->assertEquals([$secondOwner->id], collect($items)->pluck('id')->all());

        $this->assertCount(1, $this->json('get', '/api/admin/owners', ['per_page' => 1])->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표_이름을_고칠_수_있다()
    {
        $owner = Owner::factory()->create(['name' => '박지훈', 'contact' => '01023456789', 'email' => 'owner@naver.com']);

        // 휴대폰과 이메일은 대표자가 가입 때 인증하거나 넣은 값이라 보내도 바뀌지 않는다
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/owners/{$owner->id}", ['name' => '박지훈2', 'contact' => '01099998888', 'email' => 'other@naver.com'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '박지훈2');

        $owner->refresh();
        $this->assertEquals(['박지훈2', '01023456789', 'owner@naver.com'], [$owner->name, $owner->contact, $owner->email]);

        $this->json('patch', "/api/admin/owners/{$owner->id}", [])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대표를_여럿_탈퇴_처리할_수_있다()
    {
        $withdrawnOwners = Owner::factory()->count(2)->create();
        $keptOwner = Owner::factory()->create();
        // 같은 id 의 회원은 지워지지 않는다
        $sameIdUser = User::query()->findOrFail($withdrawnOwners->first()->id);
        Center::factory()->create(['owner_id' => $withdrawnOwners->first()->id, 'code' => 'KS482']);
        $withdrawnOwners->first()->update(['password' => 'Strong1234!']);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/owners', ['ids' => $withdrawnOwners->pluck('id')->all()])
            ->assertStatus(200);

        $withdrawnOwners->each(fn (Owner $owner) => $this->assertSoftDeleted($owner));
        $this->assertNotSoftDeleted($keptOwner);
        $this->assertNotSoftDeleted($sameIdUser);

        // 탈퇴한 대표는 헬스장 코드로 로그인할 수 없다
        $this->logout()
            ->json('post', '/api/owner/sign-in', ['code' => 'KS482', 'password' => 'Strong1234!'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드 또는 비밀번호가 맞지 않습니다.');
    }
}
