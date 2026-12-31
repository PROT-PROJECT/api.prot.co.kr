<?php

namespace Tests\Feature;

use App\Enums\AdminAccessPurpose;
use App\Enums\AdminAccessTarget;
use App\Enums\AdminRole;
use App\Enums\CenterTrainerStatus;
use App\Models\Admin;
use App\Models\AdminAccessLog;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\ConversationReport;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Message;
use App\Models\Payment;
use App\Models\Review;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;
use Tymon\JWTAuth\Facades\JWTAuth;

class AdminRolesTest extends BaseTestCase
{
    use CreatesConversations;

    private Admin $general;

    private Admin $settlement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
        $this->user->update(['contact' => '01012345678']);
        $this->leeJihoon->update(['contact' => '01012345678', 'email' => 'jihoon@test.com']);

        $this->general = Admin::factory()->general()->create(['name' => '운영 담당']);
        $this->settlement = Admin::factory()->settlement()->create(['name' => '정산 담당']);
    }

    private function actingAsAdmin(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin');
    }

    private function reportConversation()
    {
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        Message::factory()->for($conversation)->for($this->user, 'sender')->create(['body' => '트레이너님 연락처 알려주세요']);
        ConversationReport::factory()->for($conversation)->create(['user_id' => $this->user->id]);

        return $conversation;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름과_휴대폰은_가운데를_가린다()
    {
        $this->assertEquals(
            ['*', '이*', '이*훈', '남**수'],
            collect(['이', '이도', '이지훈', '남궁민수'])->map(fn (string $name) => StringUtils::maskNameMiddle($name))->all(),
        );
        $this->assertEquals(
            ['010-****-5678', '010-***-5678', '02-****-5678', '****1234', '****'],
            collect(['01012345678', '0101235678', '0212345678', '15881234', '1234'])->map(fn (string $contact) => StringUtils::maskContact($contact))->all(),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 역할마다_쓸_수_있는_관리자_API가_다르다()
    {
        $paths = [
            'payments' => '/api/admin/payments',
            'subscription_payments' => '/api/admin/subscription-payments',
            'users' => '/api/admin/users',
            'inquiries' => '/api/admin/inquiries',
            'conversations' => '/api/admin/conversations',
            'center' => "/api/admin/centers/{$this->gangnam->id}",
            'admins' => '/api/admin/admins',
            'access_logs' => '/api/admin/access-logs',
        ];
        $statuses = fn (Admin $admin) => collect($paths)->map(fn (string $path) => $this->actingAsAdmin($admin)->json('get', $path)->status())->all();

        $this->assertEquals(array_fill_keys(array_keys($paths), 200), $statuses($this->admin));
        $this->assertEquals([
            'payments' => 403, 'subscription_payments' => 403, 'users' => 200, 'inquiries' => 200, 'conversations' => 200, 'center' => 200, 'admins' => 403, 'access_logs' => 403,
        ], $statuses($this->general));
        $this->assertEquals([
            'payments' => 200, 'subscription_payments' => 200, 'users' => 403, 'inquiries' => 403, 'conversations' => 403, 'center' => 403, 'admins' => 403, 'access_logs' => 403,
        ], $statuses($this->settlement));

        $this->actingAsAdmin($this->settlement)->json('get', '/api/admin/users')->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE);
        $this->actingAsAdmin($this->settlement)->json('patch', '/api/admin/update', ['model_url' => "/api/admin/users/{$this->user->id}"])->assertStatus(403);
        $this->actingAsAdmin($this->settlement)->json('get', '/api/admin/admins/me')->assertStatus(200)->assertJsonPath('data.role', AdminRole::SETTLEMENT);
        $this->actingAsAdmin($this->settlement)->json('get', '/api/admin/centers')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_응답의_회원_이름과_휴대폰은_가리고_트레이너는_가리지_않는다()
    {
        $this->actingAsAdmin($this->general);

        $user = $this->json('get', "/api/admin/users/{$this->user->id}")->assertStatus(200)->json('data');
        $this->assertEquals(['이*훈', '010-****-5678'], [$user['name'], $user['contact']]);

        $centerUser = $this->json('get', "/api/admin/center-users/{$this->leeJihoon->id}")->assertStatus(200)->assertJsonMissingPath('data.email')->json('data');
        $this->assertEquals(['이*훈', '010-****-5678'], [$centerUser['name'], $centerUser['contact']]);

        $this->json('get', "/api/admin/trainers/{$this->kimMinsu->id}")->assertStatus(200)->assertJsonPath('data.name', '김민수');

        $erased = User::factory()->create(['name' => User::ERASED_NAME, 'contact' => null]);
        $this->json('get', "/api/admin/users/{$erased->id}")->assertStatus(200)->assertJsonPath('data.name', User::ERASED_NAME)->assertJsonPath('data.contact', null);

        $this->actingAs($this->owner, 'owner');
        $row = collect($this->json('get', '/api/owner/center-users')->assertStatus(200)->json('data'))->firstWhere('id', $this->leeJihoon->id);
        $this->assertEquals(['이지훈', '01012345678', 'jihoon@test.com'], [$row['name'], $row['contact'], $row['email']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_리뷰와_신고의_회원_이름도_가린다()
    {
        $review = Review::factory()->for(Lesson::factory()->completed()->create([
            'center_id' => $this->gangnam->id, 'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id,
        ]))->create();
        $conversation = $this->reportConversation();
        ConversationReport::factory()->for($conversation)->create(['trainer_id' => $this->kimMinsu->id]);

        $this->actingAsAdmin($this->general);
        $this->json('get', "/api/admin/reviews/{$review->id}")->assertStatus(200)->assertJsonPath('data.author_name', '이*훈');
        $this->assertEquals(
            ['김민수', '이*훈'],
            collect($this->json('get', "/api/admin/conversations/{$conversation->id}")->assertStatus(200)->json('data.reports'))->pluck('reporter_name')->all(),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_회원_검색은_이름과_휴대폰_전체가_같을_때만_찾는다()
    {
        $this->user->update(['nickname' => '헬린이']);
        $this->actingAsAdmin($this->general);
        $userIds = fn (string $word) => collect($this->json('get', '/api/admin/users', ['word' => $word])->assertStatus(200)->json('data'))->pluck('id')->all();
        $centerUserIds = fn (string $word) => collect($this->json('get', '/api/admin/center-users', ['word' => $word])->assertStatus(200)->json('data'))->pluck('id')->all();

        foreach (['이지훈', '010-1234-5678', '01012345678'] as $word) {
            $this->assertEquals([$this->user->id], $userIds($word), $word);
            $this->assertEquals([$this->leeJihoon->id], $centerUserIds($word), $word);
        }

        foreach (['이지', '지훈', '5678', '1234-5678'] as $word) {
            $this->assertEquals([], $userIds($word), $word);
            $this->assertEquals([], $centerUserIds($word), $word);
        }

        $this->assertEquals([$this->user->id], $userIds('헬린이'));
        $this->assertEquals([$this->user->id], $userIds('린이'));

        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
        $conversationIds = fn (string $word) => collect($this->json('get', '/api/admin/conversations', ['word' => $word])->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEquals([$conversation->id], $conversationIds('이지훈'));
        $this->assertEquals([], $conversationIds('이지'));
        $this->assertEquals([$conversation->id], $conversationIds('민수'));

        $consultation = Consultation::factory()->create(['center_user_id' => $this->leeJihoon->id]);
        $consultationIds = fn (string $word) => collect($this->json('get', '/api/admin/consultations', ['word' => $word])->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEquals([$consultation->id], $consultationIds('이지훈'));
        $this->assertEquals([], $consultationIds('이지'));
        $this->assertEquals([], $consultationIds('지훈'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원_닉네임과_명부_가입일만_수정한다()
    {
        $this->actingAsAdmin($this->general);

        $this->json('patch', "/api/admin/users/{$this->user->id}", ['name' => '김철수', 'nickname' => '새닉네임'])->assertStatus(200)->assertJsonPath('data.nickname', '새닉네임');
        $this->assertEquals('이지훈', $this->user->fresh()->name);

        $this->json('patch', "/api/admin/center-users/{$this->leeJihoon->id}", [
            'name' => '김철수', 'contact' => '01099998888', 'email' => 'other@test.com', 'joined_on' => '2026-01-02',
        ])->assertStatus(200);
        $this->assertEquals(['이지훈', '01012345678', 'jihoon@test.com', '2026-01-02'], [
            $this->leeJihoon->fresh()->name, $this->leeJihoon->fresh()->contact, $this->leeJihoon->fresh()->email, $this->leeJihoon->fresh()->joined_on,
        ]);
        $this->json('patch', "/api/admin/center-users/{$this->leeJihoon->id}", [])->assertStatus(422)->assertJsonValidationErrors('joined_on');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_수업_메모와_수업일지_내용을_보지_않는다()
    {
        $lesson = Lesson::factory()->completed()->create([
            'center_id' => $this->gangnam->id, 'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'memo' => '무릎 통증 있음',
        ]);
        $journal = LessonJournal::factory()->written()->create(['lesson_id' => $lesson->id]);

        $this->actingAsAdmin($this->general);
        $this->json('get', "/api/admin/lessons/{$lesson->id}")->assertStatus(200)
            ->assertJsonMissingPath('data.memo')
            ->assertJsonPath('data.journal', ['id' => $journal->id, 'lesson_id' => $lesson->id, 'written_at' => $journal->written_at]);

        $this->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => $lesson->status,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
            'memo' => '바꾼 메모',
        ])->assertStatus(200)->assertJsonMissingPath('data.memo');
        $this->assertEquals('무릎 통증 있음', $lesson->fresh()->memo);

        $this->json('get', '/api/admin/lesson-journals')->assertStatus(404);
        $this->json('get', "/api/admin/lesson-journals/{$journal->id}")->assertStatus(404);
        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/lesson-journals/{$journal->id}", 'review' => '고친 총평'])
            ->assertStatus(403)->assertJsonPath('message', '수업일지는 수정할 수 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_대화_목록과_상세에는_메시지가_없다()
    {
        $conversation = $this->reportConversation();

        $this->actingAsAdmin($this->general);
        $this->json('get', '/api/admin/conversations')->assertStatus(200)->assertJsonMissingPath('data.0.latest_message');
        $this->json('get', "/api/admin/conversations/{$conversation->id}")->assertStatus(200)
            ->assertJsonMissingPath('data.messages')
            ->assertJsonPath('data.message_count', 1)
            ->assertJsonPath('data.assigned_admin', null)
            ->assertJsonPath('data.can_view_original', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 최고_관리자는_신고된_대화에만_담당자를_배정한다()
    {
        $conversation = $this->reportConversation();
        $notReported = $this->createOwnerUserConversation($this->leeJihoon);
        $assign = fn ($target, array $data) => $this->json('patch', "/api/admin/conversations/{$target->id}/assignee", $data);

        $this->actingAsAdmin($this->general);
        $assign($conversation, ['admin_id' => $this->general->id])->assertStatus(403)->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE);

        $this->actingAsAdmin($this->admin);
        $assign($conversation, [])->assertStatus(422)->assertJsonValidationErrors('admin_id');
        $assign($conversation, ['admin_id' => 999])->assertStatus(403)->assertJsonPath('message', '관리자를 찾을 수 없습니다.');
        $assign($conversation, ['admin_id' => $this->settlement->id])->assertStatus(403)->assertJsonPath('message', '정산 담당자에게는 배정할 수 없습니다.');
        $assign($notReported, ['admin_id' => $this->general->id])->assertStatus(403)->assertJsonPath('message', '처리할 신고가 없습니다.');

        $assign($conversation, ['admin_id' => $this->general->id])->assertStatus(200)
            ->assertJsonPath('data.assigned_admin.id', $this->general->id)
            ->assertJsonPath('data.assigned_admin.name', '운영 담당')
            ->assertJsonPath('data.can_view_original', 0);

        $this->actingAsAdmin($this->general);
        $row = collect($this->json('get', '/api/admin/conversations', ['assignee' => Admin::ASSIGNEE_ME])->assertStatus(200)->json('data'))->sole();
        $this->assertEquals([$conversation->id, 1], [$row['id'], $row['can_view_original']]);
        $this->assertEqualsCanonicalizing(
            [$notReported->id],
            collect($this->json('get', '/api/admin/conversations', ['assignee' => Admin::ASSIGNEE_NONE])->json('data'))->pluck('id')->all(),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대화_원문은_승인을_확인할_수_없는_이_서버에서_열리지_않는다()
    {
        $conversation = $this->reportConversation();
        $conversation->update(['assigned_admin_id' => $this->general->id]);
        $openOriginal = fn () => $this->json('post', "/api/admin/conversations/{$conversation->id}/original", ['purpose' => AdminAccessPurpose::REPORT_ACTION, 'reason' => '신고 내용 확인']);

        $this->actingAsAdmin($this->admin);
        $openOriginal()->assertStatus(403)->assertJsonPath('message', '배정된 담당자만 원문을 열람할 수 있습니다.');
        $this->json('patch', "/api/admin/conversations/{$conversation->id}/reports/handle", ['last_report_id' => $conversation->reports()->max('id')])
            ->assertStatus(403)->assertJsonPath('message', '배정된 담당자만 처리할 수 있습니다.');

        $this->actingAsAdmin($this->general);
        $openOriginal()->assertStatus(403)->assertJsonPath('message', '원문 열람 승인이 필요합니다.')->assertJsonMissingPath('data');
        $this->assertEquals(0, AdminAccessLog::query()->count());
        $detail = $this->json('get', "/api/admin/conversations/{$conversation->id}")->assertJsonPath('data.center_user.name', '이*훈')->assertJsonMissingPath('data.messages')->json('data');
        $this->assertStringContainsString('****', $detail['trainer']['contact']);

        $this->json('patch', "/api/admin/conversations/{$conversation->id}/reports/handle", ['last_report_id' => $conversation->reports()->max('id')])->assertStatus(200);
        $openOriginal()->assertStatus(403)->assertJsonPath('message', '처리가 끝난 건은 원문을 열람할 수 없습니다.');
        $this->assertEquals($this->general->id, $conversation->fresh()->assigned_admin_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처리한_대화를_다시_신고하면_새_건이라_담당자를_다시_배정한다()
    {
        $conversation = $this->reportConversation();
        $conversation->update(['assigned_admin_id' => $this->general->id]);

        $this->actingAs($this->kimMinsu, 'trainer');
        $this->json('post', "/api/trainer/conversations/{$conversation->id}/reports", ['reason' => \App\Enums\ConversationReportReason::ABUSE])->assertStatus(200);
        $this->assertEquals($this->general->id, $conversation->fresh()->assigned_admin_id);

        $conversation->reports()->update(['handled_at' => now()->format('Y-m-d H:i:s')]);
        $this->actingAs($this->user);
        $this->json('post', "/api/conversations/{$conversation->id}/reports", ['reason' => \App\Enums\ConversationReportReason::SPAM])->assertStatus(200);
        $this->assertNull($conversation->fresh()->assigned_admin_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 문의는_배정된_담당자가_답변_전에만_원문을_열람한다()
    {
        $inquiry = Inquiry::factory()->anonymous()->create(['center_user_id' => $this->leeJihoon->id]);
        $answered = Inquiry::factory()->answered()->create(['center_user_id' => $this->leeJihoon->id]);
        $openOriginal = fn (Inquiry $target, array $data = ['purpose' => AdminAccessPurpose::INQUIRY_REPLY, 'reason' => '회원 연락 필요']) => $this->json('post', "/api/admin/inquiries/{$target->id}/original", $data);

        $this->actingAsAdmin($this->general);
        $this->json('get', "/api/admin/inquiries/{$inquiry->id}")->assertStatus(200)
            ->assertJsonPath('data.title', '')
            ->assertJsonPath('data.center_user.name', '이*훈')
            ->assertJsonPath('data.center_user.contact', '010-****-5678')
            ->assertJsonPath('data.can_view_original', 0);
        $openOriginal($inquiry)->assertStatus(403)->assertJsonPath('message', '배정된 담당자만 원문을 열람할 수 있습니다.');

        $this->actingAsAdmin($this->admin);
        $this->json('patch', "/api/admin/inquiries/{$answered->id}/assignee", ['admin_id' => $this->general->id])->assertStatus(403)->assertJsonPath('message', '이미 답변한 문의입니다.');
        $this->json('patch', "/api/admin/inquiries/{$inquiry->id}/assignee", ['admin_id' => $this->general->id])->assertStatus(200)->assertJsonPath('data.assigned_admin.id', $this->general->id);

        $this->actingAsAdmin($this->general);
        $this->assertEquals([$inquiry->id], collect($this->json('get', '/api/admin/inquiries', ['assignee' => Admin::ASSIGNEE_ME])->json('data'))->pluck('id')->all());
        $this->assertEquals([$answered->id], collect($this->json('get', '/api/admin/inquiries', ['assignee' => Admin::ASSIGNEE_NONE])->json('data'))->pluck('id')->all());
        $this->json('get', '/api/admin/inquiries', ['assignee' => 'all'])->assertStatus(422)->assertJsonValidationErrors('assignee');

        $openOriginal($inquiry, [])->assertStatus(422)->assertJsonValidationErrors(['purpose', 'reason']);
        $openOriginal($inquiry, ['purpose' => 'ETC', 'reason' => '확인'])->assertStatus(422)->assertJsonValidationErrors('purpose');
        $openOriginal($inquiry, ['purpose' => AdminAccessPurpose::DISPUTE, 'reason' => "첫 줄\n둘째 줄"])->assertStatus(422)->assertJsonValidationErrors('reason');
        $openOriginal($inquiry, ['purpose' => AdminAccessPurpose::DISPUTE, 'reason' => str_repeat('가', AdminAccessLog::REASON_MAX_LENGTH + 1)])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertEquals(0, AdminAccessLog::query()->count());

        $openOriginal($inquiry)->assertStatus(200)->assertJsonPath('data.center_user.name', '이지훈')->assertJsonPath('data.center_user.contact', '010-****-5678');
        $this->assertEquals([AdminAccessTarget::INQUIRY, $inquiry->id, AdminAccessPurpose::INQUIRY_REPLY], [AdminAccessLog::query()->sole()->target_type, AdminAccessLog::query()->sole()->target_id, AdminAccessLog::query()->sole()->purpose]);

        $this->json('patch', "/api/admin/inquiries/{$inquiry->id}", ['type' => $inquiry->type, 'title' => $inquiry->title, 'description' => $inquiry->description, 'answer' => '확인했습니다.'])
            ->assertStatus(200)->assertJsonPath('data.can_view_original', 0);
        $openOriginal($inquiry)->assertStatus(403)->assertJsonPath('message', '처리가 끝난 건은 원문을 열람할 수 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 최고_관리자는_원문_열람_기록을_조회한다()
    {
        $other = Admin::factory()->general()->create(['name' => '다른 담당']);
        AdminAccessLog::record($this->general, AdminAccessTarget::INQUIRY, 3, AdminAccessPurpose::INQUIRY_REPLY, '회원 연락 필요');
        $this->travel(1)->minutes();
        AdminAccessLog::record($other, AdminAccessTarget::CONVERSATION, 7, AdminAccessPurpose::REPORT_ACTION, '신고 내용 확인');
        $other->delete();

        $this->actingAsAdmin($this->admin);
        $logs = $this->json('get', '/api/admin/access-logs', ['order_by' => 'created_at', 'order_direction' => 'desc'])->assertStatus(200)->json('data');
        $this->assertEquals(
            [['다른 담당', AdminAccessTarget::CONVERSATION, 7, '신고 내용 확인'], ['운영 담당', AdminAccessTarget::INQUIRY, 3, '회원 연락 필요']],
            collect($logs)->map(fn (array $log) => [$log['admin']['name'], $log['target_type'], $log['target_id'], $log['reason']])->all(),
        );
        $this->assertNotNull($logs[0]['admin']['deleted_at']);
        $this->assertEquals([AdminAccessPurpose::REPORT_ACTION, AdminAccessPurpose::INQUIRY_REPLY], array_column($logs, 'purpose'));
        $this->assertEquals([3], collect($this->json('get', '/api/admin/access-logs', ['target_type' => AdminAccessTarget::INQUIRY])->json('data'))->pluck('target_id')->all());
        $this->assertEquals([7], collect($this->json('get', '/api/admin/access-logs', ['admin_id' => $other->id])->json('data'))->pluck('target_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 최고_관리자는_관리자_계정을_추가하고_역할을_바꾼다()
    {
        $this->actingAsAdmin($this->admin);

        $this->json('post', '/api/admin/admins', ['name' => '새 담당', 'email' => 'new@test.com', 'password' => '1234', 'role' => AdminRole::GENERAL])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->json('post', '/api/admin/admins', ['name' => '새 담당', 'email' => 'new@test.com', 'password' => 'Prot1234!', 'role' => 'OWNER'])
            ->assertStatus(422)->assertJsonValidationErrors('role');
        $created = $this->json('post', '/api/admin/admins', ['name' => '새 담당', 'email' => 'new@test.com', 'password' => 'Prot1234!', 'role' => AdminRole::SETTLEMENT])
            ->assertStatus(200)->assertJsonPath('data.role', AdminRole::SETTLEMENT)->assertJsonMissingPath('data.password')->json('data');
        $this->json('post', '/api/admin/admins', ['name' => '또 담당', 'email' => 'new@test.com', 'password' => 'Prot1234!', 'role' => AdminRole::GENERAL])
            ->assertStatus(403)->assertJsonPath('message', '이미 등록된 이메일입니다.');

        $this->logout();
        $this->adminLogin('new@test.com', 'Prot1234!')->assertStatus(200)->assertJsonPath('data.admin.role', AdminRole::SETTLEMENT);

        $this->actingAsAdmin($this->admin);
        $this->json('patch', "/api/admin/admins/{$created['id']}", ['name' => '새 운영 담당', 'role' => AdminRole::GENERAL])->assertStatus(200)
            ->assertJsonPath('data.name', '새 운영 담당')->assertJsonPath('data.role', AdminRole::GENERAL);
        $this->logout();
        $this->adminLogin('new@test.com', 'Prot1234!')->assertStatus(200);

        $this->actingAsAdmin($this->admin);
        $this->json('patch', "/api/admin/admins/{$this->admin->id}", ['name' => '이름만', 'role' => AdminRole::GENERAL])
            ->assertStatus(403)->assertJsonPath('message', '내 계정의 역할은 바꿀 수 없습니다.');
        $this->json('patch', "/api/admin/admins/{$this->admin->id}", ['name' => '이름만', 'role' => AdminRole::SUPER])->assertStatus(200);
        $this->json('patch', "/api/admin/admins/{$this->admin->id}", ['name' => '내 이름'])->assertStatus(200)
            ->assertJsonPath('data.name', '내 이름')->assertJsonPath('data.role', AdminRole::SUPER);
        $this->json('patch', "/api/admin/admins/{$created['id']}", ['name' => '새 운영 담당', 'role' => ''])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->assertEquals([['role' => AdminRole::SUPER]], collect($this->json('get', '/api/admin/admins', ['role' => AdminRole::SUPER])->json('data'))->map(fn ($row) => ['role' => $row['role']])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자를_지우거나_정산_담당자로_바꾸면_처리_전_건의_담당을_비운다()
    {
        $openInquiry = Inquiry::factory()->create(['center_user_id' => $this->leeJihoon->id, 'assigned_admin_id' => $this->general->id]);
        $answeredInquiry = Inquiry::factory()->answered()->create(['center_user_id' => $this->leeJihoon->id, 'assigned_admin_id' => $this->general->id]);
        $openConversation = $this->reportConversation();
        $openConversation->update(['assigned_admin_id' => $this->general->id]);
        $other = Admin::factory()->general()->create();
        $otherInquiry = Inquiry::factory()->create(['center_user_id' => $this->leeJihoon->id, 'assigned_admin_id' => $other->id]);

        $this->actingAsAdmin($this->admin);
        $this->json('patch', "/api/admin/admins/{$other->id}", ['name' => $other->name, 'role' => AdminRole::SETTLEMENT])->assertStatus(200);
        $this->assertNull($otherInquiry->fresh()->assigned_admin_id);

        $this->json('delete', '/api/admin/admins', ['ids' => [$this->admin->id]])->assertStatus(403)->assertJsonPath('message', '내 계정은 삭제할 수 없습니다.');
        $this->json('delete', '/api/admin/admins', ['ids' => [$this->general->id]])->assertStatus(200);

        $this->assertSoftDeleted($this->general);
        $this->assertNull($openInquiry->fresh()->assigned_admin_id);
        $this->assertNull($openConversation->fresh()->assigned_admin_id);
        $this->assertEquals($this->general->id, $answeredInquiry->fresh()->assigned_admin_id);
        $this->json('get', "/api/admin/inquiries/{$answeredInquiry->id}")->assertJsonPath('data.assigned_admin.name', '운영 담당');

        $this->logout();
        $this->adminLogin($this->general->email, '1234')->assertStatus(422);
        $this->forgetLogin()->json('get', '/api/admin/admins/me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($this->general)])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_결제는_정산_항목만_내려준다()
    {
        $payment = Payment::factory()->create([
            'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'toss_order_id' => 'PT-20260512-0001',
        ]);

        $this->actingAsAdmin($this->settlement);
        $this->json('get', "/api/admin/payments/{$payment->id}")->assertStatus(200)
            ->assertJsonPath('data.toss_order_id', 'PT-20260512-0001')
            ->assertJsonPath('data.amount', $payment->amount)
            ->assertJsonPath('data.center.id', $this->gangnam->id)
            ->assertJsonMissingPath('data.center_user')
            ->assertJsonMissingPath('data.center_user_id')
            ->assertJsonMissingPath('data.trainer')
            ->assertJsonMissingPath('data.trainer_id');
        $otherTrainer = $this->createTrainer('장인범', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->json('get', '/api/admin/payments', ['trainer_id' => $otherTrainer->id])->assertStatus(200)->assertJsonCount(1, 'data');

        $this->actingAs($this->owner, 'owner');
        $this->json('get', "/api/owner/payments/{$payment->id}")->assertStatus(200)->assertJsonPath('data.center_user.name', '이지훈')->assertJsonMissingPath('data.toss_order_id');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정산_담당자는_센터의_가입_코드와_체크인_값을_받지_않는다()
    {
        $this->gangnam->update(['check_in_code' => 'GANGNAM-QR-0512', 'beacon_uuid' => 'E2C56DB5-DFFB-48D2-B060-D0F5A71096E0', 'beacon_major' => 1]);
        $payment = Payment::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        $operationKeys = ['code', 'business_number', 'beacon_uuid', 'beacon_major', 'check_in_code', 'created_at', 'subscription'];
        $findGangnam = fn () => collect($this->json('get', '/api/admin/centers', ['per_page' => 1000])->assertStatus(200)->json('data'))->firstWhere('id', $this->gangnam->id);

        $this->actingAsAdmin($this->settlement);
        $settlementCenters = [$findGangnam(), $this->json('get', "/api/admin/payments/{$payment->id}")->assertStatus(200)->json('data.center')];
        foreach ($settlementCenters as $settlementCenter) {
            $this->assertEquals('스트롱핏 강남점', $settlementCenter['name']);
            foreach ($operationKeys as $key) {
                $this->assertArrayNotHasKey($key, $settlementCenter);
            }
        }

        $this->actingAsAdmin($this->general);
        $center = $findGangnam();
        $this->assertEquals($this->gangnam->code, $center['code']);
        $this->assertEquals('GANGNAM-QR-0512', $center['check_in_code']);
        $this->assertEquals('E2C56DB5-DFFB-48D2-B060-D0F5A71096E0', $center['beacon_uuid']);
        $this->assertArrayHasKey('subscription', $center);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_요청이_나를_최고_관리자에서_바꾼_뒤에는_관리자_계정을_바꾸지_못한다()
    {
        $otherSuper = Admin::factory()->create(['name' => '서울 본사']);
        $this->actingAsAdmin($this->admin);
        Admin::query()->whereKey($this->admin->id)->update(['role' => AdminRole::GENERAL]);

        $this->json('patch', "/api/admin/admins/{$otherSuper->id}", ['name' => '서울 본사', 'role' => AdminRole::GENERAL])
            ->assertStatus(403)->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE);
        $this->assertEquals(AdminRole::SUPER, $otherSuper->fresh()->role);

        $this->json('delete', '/api/admin/admins', ['ids' => [$otherSuper->id]])->assertStatus(403)->assertJsonPath('message', Constants::FORBIDDEN_MESSAGE);
        $this->assertNotSoftDeleted($otherSuper);
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 가입_코드를_볼_수_없는_관리자는_센터를_이름으로만_찾는다()
    {
        $this->gangnam->update(['code' => 'KS482']);
        $centerIds = fn (string $word) => collect($this->json('get', '/api/admin/centers', ['word' => $word])->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->actingAsAdmin($this->settlement);
        $this->assertEquals([], $centerIds('KS48'));
        $this->assertEquals([$this->gangnam->id], $centerIds('스트롱핏'));

        foreach ([$this->general, $this->admin] as $admin) {
            $this->actingAsAdmin($admin);
            $this->assertEquals([$this->gangnam->id], $centerIds('KS48'));
        }
    }
}
