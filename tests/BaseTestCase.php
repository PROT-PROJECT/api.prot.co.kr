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

        $this->user = User::factory()->create();
        $this->other = User::factory()->create();
        $this->admin = Admin::factory()->create();

        $this->actingAs($this->user);

        $this->form = [

        ];

        $this->guestId = uniqid();

    }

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

    public function actingAs(Authenticatable $user, $guard = null)
    {
        $this->app['auth']->forgetGuards();

        return parent::actingAs($user, $guard ?? self::getGuardOf($user));
    }

    protected static function getGuardOf(Authenticatable $account): string
    {
        return AuthUtils::getGuard($account);
    }

    protected function logout()
    {
        $this->forgetLogin();
        $this->assertGuest();
        return $this->forgetLogin();
    }

    protected function forgetLogin()
    {
        $this->app['tymon.jwt']->unsetToken();
        JWTAuth::unsetToken();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        return $this;
    }

    protected function adminLogin(string $email, string $password)
    {
        return $this->json('post', '/api/admin/login', ['email' => $email, 'password' => $password]);
    }

    protected function failLogins(string $uri, string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->json('post', $uri, ['email' => $email, 'password' => 'wrong-password'])
                ->assertStatus(422)
                ->assertJsonPath('errors.email.0', '이메일 또는 비밀번호를 잘못 입력했습니다.');
        }
    }

    protected function verifyContact(string $contact, string $accountClass = User::class): ContactVerification
    {
        return ContactVerification::factory()->verified()->create([
            'contact' => $contact,
            'account_type' => ContactVerification::getAccountType($accountClass),
        ]);
    }

    protected function getTokenTtlMinutes(string $token): int
    {
        $payload = JWTAuth::setToken($token)->getPayload();
        JWTAuth::unsetToken();

        return intdiv($payload->get('exp') - $payload->get('iat'), 60);
    }

    protected function fakeFcm(?Closure $respond = null): void
    {
        config(['services.fcm.credentials' => 'tests/Fixtures/firebase-credentials.json']);
        Cache::put(Fcm::ACCESS_TOKEN_CACHE_KEY, 'test-access-token');

        Http::preventStrayRequests();
        Http::fake([
            'fcm.googleapis.com/*' => $respond ?? Http::response(['name' => 'projects/prot-test/messages/1']),
        ]);
    }

    protected function getSentMessages(): array
    {
        return Http::recorded()
            ->mapWithKeys(fn (array $pair) => [$pair[0]['message']['token'] => $pair[0]['message']])
            ->all();
    }

    protected function discardMediaConversions(): void
    {
        config([
            'queue.connections.discard' => ['driver' => 'null'],
            'media-library.queue_connection_name' => 'discard',
        ]);
    }

    protected function changeWhenLocked(Model $model, Closure $change): void
    {
        $this->changeOnceWhenRead($model, $change, true);
    }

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