<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationReportReason;
use App\Enums\MessageType;
use App\Models\CenterTrainer;
use App\Models\ContactVerification;
use App\Models\ConversationReport;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Utils\Constants;
use Illuminate\Testing\TestResponse;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 관리자의 회원, 트레이너 계정 이용 정지와 해제 (사용자 지시 12-14, 정해야할것 관리자-6).
 * 정지하면 로그인, 계정 복구, 같은 번호의 재가입이 막히고 쓰던 토큰도 끊긴다. 탈퇴해도 정지는 이어진다 (SuspendsAccount).
 * 지금은 2026-05-12 15:00 이고, 강남점 회원 이지훈(user)과 트레이너 김민수로 본다 (CreatesConversations)
 */
class AccountSuspensionsTest extends BaseTestCase
{
    use CreatesConversations;

    const SUSPENDED_MESSAGE = '이용이 정지된 계정입니다.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
    }

    private static function getAdminPath(User|Trainer $account): string
    {
        return $account instanceof Trainer ? '/api/admin/trainers' : '/api/admin/users';
    }

    // 관리자 화면의 이용 정지(1), 정지 해제(0)
    private function changeSuspension(User|Trainer $account, mixed $isSuspended = 1): TestResponse
    {
        // 앞 요청의 토큰이 남아 있으면 actingAs 한 관리자의 발급 시각 대신 읽힌다
        return $this->forgetLogin()->actingAs($this->admin, 'admin')
            ->json('patch', self::getAdminPath($account) . "/{$account->id}/suspension", ['is_suspended' => $isSuspended]);
    }

    private function findAccount(User|Trainer $account): User|Trainer
    {
        return $account::withTrashed()->findOrFail($account->id);
    }

    // 며칠 전에 탈퇴한 계정으로 바꾼다
    private function withdraw(User|Trainer $account, int $daysAgo): void
    {
        $account->delete();
        $account->newQueryWithoutScopes()->whereKey($account->id)->update(['deleted_at' => now()->subDays($daysAgo)]);
    }

    // 같은 번호를 다시 인증한다 (막힌 로그인, 가입은 인증을 소비하지 않아 앞의 인증이 남아 있다)
    private function reverifyContact(User|Trainer $account, string $contact): void
    {
        ContactVerification::query()->where('contact', $contact)->delete();
        $this->verifyContact($contact, $account::class);
    }

    private function signIn(User|Trainer $account, string $contact): TestResponse
    {
        $this->reverifyContact($account, $contact);

        return $this->json('post', self::getPathPrefix($account) . '/sign-in', ['contact' => $contact]);
    }

    private function signUp(User|Trainer $account, string $contact): TestResponse
    {
        $this->reverifyContact($account, $contact);

        return $this->json('post', self::getPathPrefix($account) . '/sign-up', [
            'name' => '새가입자',
            'contact' => $contact,
            'gender' => 'MALE',
            'agrees' => ['terms' => 1, 'privacy' => 1, 'age' => 1, 'marketing' => 0, 'profile' => 1],
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_정지한_계정은_쓰던_토큰과_기기_푸시가_끊기고_로그인할_수_없다()
    {
        foreach ([[$this->user, '/api/users/me'], [$this->kimMinsu, '/api/trainer/trainers/me']] as [$account, $myInfoPath]) {
            $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)];
            PushToken::factory()->for($account, 'account')->create();
            $this->forgetLogin()->json('get', $myInfoPath, [], $headers)->assertStatus(200);

            $this->changeSuspension($account)->assertStatus(200);

            $this->assertEquals('2026-05-12 15:00:00', $account->fresh()->suspended_at);
            $this->assertEquals(0, $account->pushTokens()->count());
            $this->forgetLogin()->json('get', $myInfoPath, [], $headers)
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            $this->forgetLogin()->json('post', self::getPathPrefix($account) . '/renew-token', [], $headers)->assertStatus(401);

            $this->signIn($account, $account->contact)
                ->assertStatus(403)
                ->assertJsonPath('message', self::SUSPENDED_MESSAGE)
                ->assertJsonMissingPath('data.token');
        }

        // 정지하지 않은 다른 회원은 그대로 로그인한다
        $this->signIn($this->other, $this->other->contact)->assertStatus(200)->assertJsonPath('data.result', 'signed_in');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증하지_않은_번호로는_정지된_계정인지_알_수_없다()
    {
        $this->changeSuspension($this->user)->assertStatus(200);

        $this->forgetLogin()->json('post', '/api/sign-in', ['contact' => $this->user->contact])
            ->assertStatus(403)
            ->assertJsonPath('message', ContactVerification::REQUIRED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지를_해제하면_다시_로그인할_수_있다()
    {
        foreach ([$this->user, $this->kimMinsu] as $account) {
            $this->changeSuspension($account)->assertStatus(200);
            $this->changeSuspension($account, 0)->assertStatus(200);

            $this->assertNull($account->fresh()->suspended_at);
            $this->signIn($account, $account->contact)->assertStatus(200)->assertJsonPath('data.result', 'signed_in');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_정지한_계정을_다시_정지해도_처음_정지한_시각이_남는다()
    {
        $this->changeSuspension($this->user)->assertStatus(200);
        $this->travel(2)->days();
        $this->changeSuspension($this->user)->assertStatus(200);

        $this->assertEquals('2026-05-12 15:00:00', $this->user->fresh()->suspended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지된_회원이_탈퇴_처리돼도_계정을_복구하거나_같은_번호로_다시_가입할_수_없다()
    {
        $contact = $this->user->contact;
        $this->changeSuspension($this->user)->assertStatus(200);
        $this->json('delete', '/api/admin/users', ['ids' => [$this->user->id]])->assertStatus(200);
        $this->assertSoftDeleted($this->user);

        $this->signIn($this->user, $contact)->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);
        $this->json('post', '/api/sign-in/restore', ['contact' => $contact])->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);
        $this->assertSoftDeleted($this->user);

        // 재가입을 막는 7일이 지나도 같다
        $this->travel(8)->days();
        $this->signUp($this->user, $contact)->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);
        $this->assertEquals(0, User::query()->where('contact', $contact)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 먼저_탈퇴한_계정도_정지해서_재가입을_막을_수_있다()
    {
        foreach ([$this->user, $this->kimMinsu] as $account) {
            $contact = $account->contact;
            $this->withdraw($account, 1);

            $this->changeSuspension($account)->assertStatus(200);

            $this->travel(8)->days();
            $this->signUp($account, $contact)->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);

            // 정지를 해제하면 7일이 지난 번호라 새로 가입한다
            $this->changeSuspension($account, 0)->assertStatus(200);
            $this->signUp($account, $contact)->assertStatus(200);
            $this->travelBack();
            $this->travelTo('2026-05-12 15:00:00');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지된_탈퇴_계정은_개인정보를_지울_때_재가입을_막을_휴대폰_번호만_남기고_해제하면_지운다()
    {
        foreach ([$this->user, $this->kimMinsu] as $account) {
            $contact = $account->contact;
            $this->changeSuspension($account)->assertStatus(200);
            $this->withdraw($account, 7);

            $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

            $erased = $this->findAccount($account);
            $this->assertEquals(['알 수 없음', $contact], [$erased->name, $erased->contact]);
            $this->assertNotNull($erased->personal_info_erased_at);
            $this->signUp($account, $contact)->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);

            $this->changeSuspension($account, 0)->assertStatus(200);

            $this->assertNull($this->findAccount($account)->contact);
            $this->signUp($account, $contact)->assertStatus(200);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 신고를_처리하기_전에_탈퇴한_계정은_7일이_지나도_정지해서_재가입을_막을_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        // 신고당한 계정과 신고한 계정이 모두 탈퇴하고 7일이 지났다
        foreach ([[$this->user, 'trainer_id', $this->kimMinsu], [$this->kimMinsu, 'user_id', $this->user]] as [$reported, $reporterKey, $reporter]) {
            ConversationReport::query()->delete();
            $this->createMessage($conversation, $reported);
            $report = ConversationReport::factory()->for($conversation)->create([$reporterKey => $reporter->id, 'reason' => ConversationReportReason::ABUSE]);
            $contact = $reported->contact;
            $this->withdraw($reported, 8);
            $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

            // 신고당한 계정은 연락처가 남아 정지할 수 있다
            $this->assertEquals(['알 수 없음', $contact], [$this->findAccount($reported)->name, $this->findAccount($reported)->contact]);
            $this->changeSuspension($reported)->assertStatus(200);

            $report->update(['handled_at' => now()]);
            $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

            $this->assertNotNull($this->findAccount($reported)->personal_info_erased_at);
            $this->signUp($reported, $contact)->assertStatus(403)->assertJsonPath('message', self::SUSPENDED_MESSAGE);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 신고한_계정과_정지하지_않고_신고를_처리한_계정은_연락처를_지운다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $this->createMessage($conversation, $this->user);
        $this->createMessage($conversation, $this->kimMinsu);
        $report = ConversationReport::factory()->for($conversation)->create(['trainer_id' => $this->kimMinsu->id, 'reason' => ConversationReportReason::ABUSE]);
        $this->withdraw($this->user, 8);
        $this->withdraw($this->kimMinsu, 8);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertNull($this->findAccount($this->kimMinsu)->contact);
        $this->assertNotNull($this->findAccount($this->user)->contact);

        $report->update(['handled_at' => now()]);
        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertNull($this->findAccount($this->user)->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예전_계정을_정지하면_같은_번호로_다시_가입한_계정도_같이_정지한다()
    {
        $contact = $this->user->contact;
        $this->withdraw($this->user, 8);
        $newUserId = $this->signUp($this->user, $contact)->assertStatus(200)->json('data.user.id');
        $newUser = User::query()->findOrFail($newUserId);
        // 같은 번호의 트레이너 계정은 따로 정지한다
        $this->kimMinsu->update(['contact' => $contact]);

        $this->changeSuspension($this->user)->assertStatus(200);

        $this->assertNotNull($newUser->fresh()->suspended_at);
        $this->assertNull($this->kimMinsu->fresh()->suspended_at);

        // 새 계정에서 해제해도 예전 계정의 정지가 남아 로그인이 막히지 않는다
        $this->changeSuspension($newUser, 0)->assertStatus(200);
        $this->assertNull($this->findAccount($this->user)->suspended_at);
        $this->signIn($newUser, $contact)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름이_알_수_없음인_계정도_복구_기간_안에는_정지를_해제해도_휴대폰_번호가_남는다()
    {
        $this->user->update(['name' => User::ERASED_NAME]);
        $contact = $this->user->contact;
        $this->changeSuspension($this->user)->assertStatus(200);
        $this->withdraw($this->user, 1);

        $this->changeSuspension($this->user, 0)->assertStatus(200);

        $this->assertEquals($contact, $this->findAccount($this->user)->contact);
        $this->assertFalse($this->findAccount($this->user)->isPersonalInfoErased());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호까지_지운_계정은_정지할_수_없다()
    {
        $this->withdraw($this->user, 7);
        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->changeSuspension($this->user)->assertStatus(403)->assertJsonPath('message', '개인정보를 지운 계정은 정지할 수 없습니다.');
        $this->assertNull($this->findAccount($this->user)->suspended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지된_트레이너는_회원앱_목록과_프로필과_예약에서_제외된다()
    {
        $lee = $this->createTrainer('이서준', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id]);
        $listedIds = fn (array $query = []) => collect($this->actingAs($this->user, 'api')->json('get', '/api/trainers', $query)->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->kimMinsu->id, $lee->id], $listedIds());
        $this->assertEquals([$this->kimMinsu->id], $listedIds(['is_mine' => 1]));

        $this->changeSuspension($this->kimMinsu)->assertStatus(200);

        $this->assertEquals([$lee->id], $listedIds());
        $this->assertEquals([], $listedIds(['is_mine' => 1]));
        $this->json('get', "/api/trainers/{$this->kimMinsu->id}")->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
        $this->assertFalse(CenterTrainer::isBookable($this->gangnam->id, $this->kimMinsu));
        $this->assertTrue(CenterTrainer::isBookable($this->gangnam->id, $lee));

        $this->changeSuspension($this->kimMinsu, 0)->assertStatus(200);
        $this->assertEqualsCanonicalizing([$this->kimMinsu->id, $lee->id], $listedIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지된_상대에게는_메시지를_보낼_수_없고_해제하면_보낼_수_있다()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $send = fn (User|Trainer $sender) => $this->actingAs($sender, $sender instanceof Trainer ? 'trainer' : 'api')
            ->json('post', self::getPathPrefix($sender) . "/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => '안녕하세요']);

        foreach ([[$this->kimMinsu, $this->user], [$this->user, $this->kimMinsu]] as [$suspended, $sender]) {
            $this->changeSuspension($suspended)->assertStatus(200);
            $send($sender)->assertStatus(403)->assertJsonPath('message', '대화할 수 없는 상대입니다.');

            $this->changeSuspension($suspended, 0)->assertStatus(200);
            $send($sender)->assertStatus(200);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_계정을_활동_중과_정지와_탈퇴로_나눠_조회할_수_있다()
    {
        foreach ([User::class, Trainer::class] as $accountClass) {
            $active = $accountClass::query()->firstOrFail();
            $accountClass::query()->whereKeyNot($active->id)->delete();
            $accountClass::onlyTrashed()->update(['deleted_at' => now()->subYear()]);
            $oldIds = $accountClass::onlyTrashed()->pluck('id')->all();
            $suspended = $accountClass::factory()->create();
            $withdrawn = $accountClass::factory()->withdrawn()->create();
            $suspendedWithdrawn = $accountClass::factory()->withdrawn(2)->create();
            $path = self::getAdminPath($active);
            $this->changeSuspension($suspended)->assertStatus(200);
            $this->changeSuspension($suspendedWithdrawn)->assertStatus(200);
            // 앞에서 만들어 둔 다른 계정은 빼고 본다
            $listedIds = fn (array $query) => collect($this->json('get', $path, $query)->assertStatus(200)->json('data'))->pluck('id')->diff($oldIds)->values()->all();

            $this->assertEquals([$active->id], $listedIds(['status' => AccountStatus::ACTIVE]));
            $this->assertEqualsCanonicalizing([$suspended->id, $suspendedWithdrawn->id], $listedIds(['status' => AccountStatus::SUSPENDED]));
            $this->assertEqualsCanonicalizing([$withdrawn->id, $suspendedWithdrawn->id], $listedIds(['status' => AccountStatus::WITHDRAWN]));
            $this->assertEquals([$withdrawn->id, $suspendedWithdrawn->id], $listedIds(['status' => AccountStatus::WITHDRAWN, 'order_by' => 'deleted_at', 'order_direction' => 'desc']));
            // 상태를 보내지 않으면(다른 화면의 트레이너 필터) 탈퇴하지 않은 계정이 모두 온다
            $this->assertEqualsCanonicalizing([$active->id, $suspended->id], $listedIds([]));
            $this->json('get', $path, ['status' => 'suspended'])->assertStatus(422)->assertJsonValidationErrors('status');

            // 정지된 채 탈퇴한 계정도 상세를 열어 해제할 수 있다
            $this->json('get', "{$path}/{$suspendedWithdrawn->id}")
                ->assertStatus(200)
                ->assertJsonPath('data.suspended_at', '2026-05-12 15:00:00');
            $this->json('get', "{$path}/{$active->id}")->assertStatus(200)->assertJsonPath('data.suspended_at', null);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정지_시각은_관리자에게만_내려간다()
    {
        $this->actingAs($this->user, 'api')->json('get', '/api/users/me')->assertStatus(200)->assertJsonMissingPath('data.suspended_at');
        $this->actingAs($this->kimMinsu, 'trainer')->json('get', '/api/trainer/trainers/me')->assertStatus(200)->assertJsonMissingPath('data.suspended_at');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자만_계정을_정지할_수_있고_정지_여부를_보내야_한다()
    {
        $path = "/api/admin/users/{$this->other->id}/suspension";

        foreach ([[$this->user, 'api'], [$this->kimMinsu, 'trainer'], [$this->owner, 'owner']] as [$account, $guard]) {
            $this->forgetLogin()->json('patch', $path, ['is_suspended' => 1], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])->assertStatus(401);
        }
        $this->assertNull($this->other->fresh()->suspended_at);

        foreach ([null, '정지'] as $isSuspended) {
            $this->changeSuspension($this->other, $isSuspended)->assertStatus(422)->assertJsonValidationErrors('is_suspended');
        }
    }
}
