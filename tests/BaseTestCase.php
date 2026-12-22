<?php

namespace Tests;

use App\Models\Admin;
use App\Models\ContactVerification;
use App\Models\User;
use App\Services\Fcm;
use App\Utils\AuthUtils;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tymon\JWTAuth\Facades\JWTAuth;

class BaseTestCase extends TestCase
{
    use RefreshDatabase;

    protected $user;

    protected $other;

    protected $admin;

    protected $form;

    protected $guestId;

    private $dumpable = false;


    protected function setUp(): void
    {
        parent::setUp();

        // user, other 는 회원이다. 대표는 Owner::factory(), 트레이너는 Trainer::factory() 로 만든다
        $this->user = User::factory()->create();
        $this->other = User::factory()->create();
        // 관리자는 admins 의 계정이고 관리자 API 는 admin 가드로 로그인해야 쓸 수 있다: $this->actingAs($this->admin, 'admin')
        $this->admin = Admin::factory()->create();

        $this->actingAs($this->user);

        $this->form = [

        ];

        $this->guestId = uniqid();

    }

    // 항상 guest id 포함
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $result = parent::json($method, $uri, [
            ...$data,
            'guest_id' => $this->guestId,
        ], $headers, $options);
        if ($this->dumpable) {
            dump($result->decodeResponseJson());
            $this->dumpable = false;
        }
        return $result;
    }


    protected function addFakeImages(string $collection, int $count = 2)
    {
        $imgs = [];
        for ($i = 0; $i < $count; $i++) {
            $imgs[] = ['file' => \Illuminate\Http\UploadedFile::fake()->image("image{$i}.jpg")];
        }
        $this->form = array_merge($this->form, [
            $collection => $imgs
        ]);
        return $this;
    }

    protected function addFakeImage(string $collection, int $count = 1)
    {
        $img = [];
        for ($i = 0; $i < $count; $i++) {
            $img[] = ['file' => \Illuminate\Http\UploadedFile::fake()->image("image{$i}.jpg")];
        }
        $this->form = array_merge($this->form, [
            $collection => $img
        ]);
        return $this;
    }

    protected function clearForm()
    {
        $this->form = [];
        return $this;
    }

    /*
     * 가드를 적지 않으면 계정 종류의 가드(관리자 admin, 트레이너 trainer, 대표 owner, 회원 api)로 로그인하고, 다른 가드에 남은 사람은 지운다.
     * 실제 요청은 앱을 새로 띄워 토큰 하나로 가드 하나만 사람을 찾지만, 테스트는 한 앱으로 요청을 이어 보낸다.
     * 그래서 앞의 actingAs($this->admin, 'admin') 이나 관리자, 트레이너, 대표 요청(GuardMiddleware 의 shouldUse)이 바꾼 기본 가드와
     * 그 가드에 남은 사람이 다음 요청까지 남아, 회원으로 바꾼 뒤에도 관리자, 트레이너, 대표 API 가 통하거나 회원이 다른 가드에 들어간다
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::actingAs($user, $guard ?? self::getGuardOf($user));
    }

    // 계정 종류의 가드 (AuthUtils)
    protected static function getGuardOf(Authenticatable $account): string
    {
        return AuthUtils::getGuard($account);
    }

    // 비로그인 상태로 둔다. 남은 토큰, 가드, 기본 가드를 forgetLogin 과 같게 지운다
    // assertGuest 가 앞 요청에 실린 토큰을 다시 읽어 JWT 에 남기므로 확인한 뒤 한 번 더 지운다 (남기면 다음 요청이 헤더 대신 그 토큰으로 인증된다)
    protected function logout()
    {
        $this->forgetLogin();
        $this->assertGuest();
        return $this->forgetLogin();
    }

    // 로그인 요청이 가드에 남긴 토큰과 사용자 정보를 지워, 다음 요청이 헤더의 토큰만으로 인증되게 한다
    // auth()->logout() 은 토큰을 무효화하므로 쓰지 않는다
    // 가드가 쓰는 JWT(tymon.jwt)와 JWTAuth 파사드(tymon.jwt.auth)는 토큰을 따로 들고 있어 둘 다 지운다.
    // 가드 쪽을 남기면 다음 요청이 헤더 대신 앞 요청의 토큰으로 인증된다
    // 기본 가드도 api 로 되돌린다. 관리자, 트레이너, 대표 요청(GuardMiddleware 의 shouldUse), 트레이너, 대표 로그인(RespondsWithToken)이나
    // actingAs($this->admin) 뒤에는 기본 가드가 admin, trainer, owner 로 남아, 다음 요청에서 가드를 적지 않은 auth() 가 회원 토큰을 그 가드로 읽는다
    protected function forgetLogin()
    {
        $this->app['tymon.jwt']->unsetToken();
        JWTAuth::unsetToken();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        return $this;
    }

    // 관리자 로그인 요청 (팩토리 계정의 비밀번호는 1234)
    protected function adminLogin(string $email, string $password)
    {
        return $this->json('post', '/api/admin/login', ['email' => $email, 'password' => $password]);
    }

    // 이메일 로그인 주소($uri)에 틀린 비밀번호로 $times 번 로그인해 실패 횟수를 쌓는다 (마리오부킹 AuthTest 의 failLogins)
    protected function failLogins(string $uri, string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->json('post', $uri, ['email' => $email, 'password' => 'wrong-password'])
                ->assertStatus(422)
                ->assertJsonPath('errors.email.0', '이메일 또는 비밀번호를 잘못 입력했습니다.');
        }
    }

    // 휴대폰 인증을 마친 상태로 둔다 (가입, 로그인, 계정 복구, 비밀번호 찾기). $accountClass 는 인증을 쓸 계정 표다 (회원앱 User, 트레이너앱 Trainer, 대표 웹 Owner)
    protected function verifyContact(string $contact, string $accountClass = User::class): ContactVerification
    {
        return ContactVerification::factory()->verified()->create([
            'contact' => $contact,
            'account_type' => ContactVerification::getAccountType($accountClass),
        ]);
    }

    // 토큰의 유효 시간(분). 발급 시각(iat)부터 만료 시각(exp)까지다
    protected function getTokenTtlMinutes(string $token): int
    {
        $payload = JWTAuth::setToken($token)->getPayload();
        JWTAuth::unsetToken();

        return intdiv($payload->get('exp') - $payload->get('iat'), 60);
    }

    /*
     * 기기 푸시가 실제 FCM 에 닿지 않게 한다 (App\Services\Fcm). 접근 토큰은 캐시에 넣어 Google 인증 서버에 가지 않고,
     * FCM 요청은 Http::fake 로 받는다. $respond 를 주면 요청마다 그 응답을 돌려준다 (없어진 토큰 응답 등)
     */
    protected function fakeFcm(?Closure $respond = null): void
    {
        config(['services.fcm.credentials' => 'tests/Fixtures/firebase-credentials.json']);
        Cache::put(Fcm::ACCESS_TOKEN_CACHE_KEY, 'test-access-token');

        Http::preventStrayRequests();
        Http::fake([
            'fcm.googleapis.com/*' => $respond ?? Http::response(['name' => 'projects/prot-test/messages/1']),
        ]);
    }

    // fakeFcm 이 받은 기기 푸시 내용 (토큰 => FCM message). 같은 토큰에 여러 번 보냈으면 마지막 것이다
    protected function getSentMessages(): array
    {
        return Http::recorded()
            ->mapWithKeys(fn (array $pair) => [$pair[0]['message']['token'] => $pair[0]['message']])
            ->all();
    }

    /*
     * 미디어 경량본(WebP) 변환 작업을 큐에 넣고 버린다. 테스트 큐가 sync 라 시더의 트레이너 사진 9장을 붙일 때마다 변환이 돌아 시더 한 번이 2초 넘게 늘어난다.
     * 화면 값을 보는 시더 테스트만 부른다 (경량본이 없으면 useMedia 가 원본 주소를 내려준다). 변환 자체는 이미지 업로드 테스트가 본다
     */
    protected function discardMediaConversions(): void
    {
        config([
            'queue.connections.discard' => ['driver' => 'null'],
            'media-library.queue_connection_name' => 'discard',
        ]);
    }

    /*
     * 요청이 트랜잭션 안에서 이 행을 처음 읽는 때(잠그는 조회) 한 번 $change 를 부른다.
     * 잠금 전 확인 뒤 잠금을 기다리는 사이 다른 요청이 먼저 바꾸거나 만든 순서를 흉내 낸다. 실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다
     */
    protected function changeWhenLocked(Model $model, Closure $change): void
    {
        $this->changeOnceWhenRead($model, $change, true);
    }

    /*
     * 요청이 트랜잭션 밖에서 이 행을 처음 읽은 때(경로 모델 바인딩) 한 번 $change 를 부른다.
     * 요청이 행을 읽은 뒤 잠그기 전에 다른 요청이 먼저 처리한 순서를 흉내 낸다. 실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다
     */
    protected function changeAfterRead(Model $model, Closure $change): void
    {
        $this->changeOnceWhenRead($model, $change, false);
    }

    private function changeOnceWhenRead(Model $model, Closure $change, bool $isInTransaction): void
    {
        $isChanged = false;
        $outsideTransactionLevel = DB::transactionLevel();

        $model::retrieved(function (Model $retrievedModel) use ($model, $change, $isInTransaction, &$isChanged, $outsideTransactionLevel) {
            $isReadInTransaction = DB::transactionLevel() > $outsideTransactionLevel;

            if (!$isChanged && $retrievedModel->is($model) && $isReadInTransaction === $isInTransaction) {
                $isChanged = true;
                $change();
            }
        });
    }

    /*
     * 요청이 트랜잭션 안에서 이 행들을 처음 읽은 순서를 적는다 (잠그는 순서 확인. 행을 잠그는 조회는 트랜잭션 안에서 그 행을 처음 읽는 조회다).
     * 글자 키를 주면 그 이름으로, 주지 않으면 모델 이름으로 적는다. 같은 모델의 행 여럿(고칠 명부 행과 같은 번호 명부 행 등)을 나눠 볼 때 키로 이름을 붙인다.
     * $createdModelClasses 의 행을 만드는 때(외래 키 검사가 가리키는 행에 공유 잠금을 거는 때)도 'new 모델 이름' 으로 같이 적는다.
     * 요청을 보낸 뒤 돌려받은 목록을 본다. 실제 교착은 SQLite 테스트 DB 로 재현되지 않는다
     */
    protected function recordLockOrder(array $models, array $createdModelClasses = []): Collection
    {
        $order = collect();
        $outsideTransactionLevel = DB::transactionLevel();
        $record = function (string $entry) use ($order, $outsideTransactionLevel) {
            if (DB::transactionLevel() > $outsideTransactionLevel && !$order->contains($entry)) {
                $order->push($entry);
            }
        };

        foreach ($models as $label => $model) {
            $entry = is_string($label) ? $label : class_basename($model);

            $model::retrieved(function (Model $retrievedModel) use ($model, $record, $entry) {
                if ($retrievedModel->is($model)) {
                    $record($entry);
                }
            });
        }

        foreach ($createdModelClasses as $modelClass) {
            $modelClass::creating(fn () => $record('new ' . class_basename($modelClass)));
        }

        return $order;
    }

    protected function debug()
    {
        $this->dumpable = true;
        return $this;
    }


}