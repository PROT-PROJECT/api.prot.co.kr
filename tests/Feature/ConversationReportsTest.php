<?php

namespace Tests\Feature;

use App\Enums\ConversationReportReason;
use App\Enums\ConversationReportStatus;
use App\Models\Conversation;
use App\Models\ConversationReport;
use App\Enums\NotificationType;
use App\Models\Notification;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 12 메시지의 대화 신고 (사용자 지시 12-14, Apple 1.2 심사 대응): 회원앱, 트레이너앱 대화 머리줄의 신고와 관리자 대화 목록의 신고 확인, 처리 완료.
 * 로그인한 회원은 강남점 이지훈이고 트레이너는 김민수다 (CreatesConversations)
 */
class ConversationReportsTest extends BaseTestCase
{
    use CreatesConversations;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
        $this->conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
    }

    private function report(?string $reason = ConversationReportReason::ABUSE, ?Conversation $conversation = null, string $prefix = '/api')
    {
        $conversation ??= $this->conversation;

        return $this->json('post', "{$prefix}/conversations/{$conversation->id}/reports", ['reason' => $reason]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너와의_대화를_사유를_골라_신고할_수_있다()
    {
        $this->report(ConversationReportReason::SEXUAL)->assertStatus(200)->assertJsonPath('success', true);

        $report = ConversationReport::query()->sole();
        $this->assertEquals(
            [$this->conversation->id, $this->user->id, null, ConversationReportReason::SEXUAL, null],
            [$report->conversation_id, $report->user_id, $report->trainer_id, $report->reason, $report->handled_at],
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원과의_대화를_신고할_수_있다()
    {
        $this->actingAs($this->kimMinsu);
        $this->report(ConversationReportReason::SPAM, prefix: '/api/trainer')->assertStatus(200);

        $report = ConversationReport::query()->sole();
        $this->assertEquals([null, $this->kimMinsu->id, ConversationReportReason::SPAM], [$report->user_id, $report->trainer_id, $report->reason]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너는_대표와의_대화도_신고할_수_있다()
    {
        $this->report(conversation: $this->createOwnerUserConversation($this->leeJihoon))->assertStatus(200);

        $this->actingAs($this->kimMinsu);
        $this->report(conversation: $this->createOwnerTrainerConversation($this->kimMinsu), prefix: '/api/trainer')->assertStatus(200);

        $this->assertEquals(2, ConversationReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 참여하지_않은_대화는_신고할_수_없다()
    {
        $this->actingAs($this->other);
        $this->report()->assertStatus(403)->assertJsonPath('message', Conversation::NOT_PARTICIPANT_MESSAGE);

        $this->actingAs($this->createTrainer('장인범', []));
        $this->report(prefix: '/api/trainer')->assertStatus(403)->assertJsonPath('message', Conversation::NOT_PARTICIPANT_MESSAGE);

        $this->assertEquals(0, ConversationReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 목록에_없는_사유로는_신고할_수_없다()
    {
        foreach ([null, 'NOT_LISTED', 0] as $reason) {
            $this->json('post', "/api/conversations/{$this->conversation->id}/reports", ['reason' => $reason])
                ->assertStatus(422)
                ->assertJsonValidationErrors('reason');
        }

        $this->assertEquals(0, ConversationReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처리하기_전의_신고가_있으면_같은_대화를_다시_신고할_수_없고_처리한_뒤에는_신고할_수_있다()
    {
        $this->report()->assertStatus(200);
        $this->report(ConversationReportReason::SPAM)->assertStatus(403)->assertJsonPath('message', '이미 신고한 대화입니다.');

        // 상대는 같은 대화를 따로 신고할 수 있다
        $this->actingAs($this->kimMinsu);
        $this->report(prefix: '/api/trainer')->assertStatus(200);
        $this->assertEquals(2, ConversationReport::query()->count());

        ConversationReport::query()->update(['handled_at' => now()]);
        $this->actingAs($this->user);
        $this->report(ConversationReportReason::SPAM)->assertStatus(200);
        $this->assertEquals(3, ConversationReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_신고된_대화를_처리_상태로_골라_조회할_수_있다()
    {
        $pending = $this->conversation;
        $handled = $this->createConversation(null, $this->kimMinsu);
        $notReported = $this->createOwnerUserConversation($this->leeJihoon);
        ConversationReport::factory()->for($pending)->create(['user_id' => $this->user->id]);
        ConversationReport::factory()->for($pending)->handled()->create(['trainer_id' => $this->kimMinsu->id]);
        ConversationReport::factory()->for($handled)->handled()->create(['user_id' => $this->user->id]);

        $this->actingAs($this->admin, 'admin');
        $listedIds = fn (array $query) => collect($this->json('get', '/api/admin/conversations', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$pending->id], $listedIds(['report_status' => ConversationReportStatus::PENDING]));
        $this->assertEquals([$handled->id], $listedIds(['report_status' => ConversationReportStatus::HANDLED]));
        $this->assertEqualsCanonicalizing([$pending->id, $handled->id, $notReported->id], $listedIds([]));
        $this->json('get', '/api/admin/conversations', ['report_status' => 'pending'])->assertStatus(422)->assertJsonValidationErrors('report_status');

        $row = $this->json('get', '/api/admin/conversations', ['report_status' => ConversationReportStatus::PENDING])->json('data.0');
        $this->assertEquals([2, 1], [$row['report_count'], $row['pending_report_count']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_대화_상세에서_신고_내용을_보고_처리_완료로_바꿀_수_있다()
    {
        ConversationReport::factory()->for($this->conversation)->create(['user_id' => $this->user->id, 'reason' => ConversationReportReason::SEXUAL]);
        ConversationReport::factory()->for($this->conversation)->create(['trainer_id' => $this->kimMinsu->id, 'reason' => ConversationReportReason::ETC]);
        $handledAt = now()->subDays(3)->format('Y-m-d H:i:s');
        $oldReport = ConversationReport::factory()->for($this->conversation)->create(['user_id' => $this->user->id, 'handled_at' => $handledAt]);
        $otherReport = ConversationReport::factory()->for($this->createOwnerUserConversation($this->leeJihoon))->create(['user_id' => $this->user->id]);

        $this->actingAs($this->admin, 'admin');
        $reports = $this->json('get', "/api/admin/conversations/{$this->conversation->id}")->assertStatus(200)->json('data.reports');
        // 최근 신고부터
        $this->assertEquals(
            [['이*훈', 'user', ConversationReportReason::ABUSE], ['김민수', 'trainer', ConversationReportReason::ETC], ['이*훈', 'user', ConversationReportReason::SEXUAL]],
            collect($reports)->map(fn (array $report) => [$report['reporter_name'], $report['reporter_type'], $report['reason']])->all(),
        );

        $this->json('patch', "/api/admin/conversations/{$this->conversation->id}/assignee", ['admin_id' => $this->admin->id])->assertStatus(200);

        $handleReports = fn (array $data) => $this->json('patch', "/api/admin/conversations/{$this->conversation->id}/reports/handle", $data);
        $handleReports([])->assertStatus(422)->assertJsonValidationErrors('last_report_id');

        // 관리자가 상세를 보는 사이 들어온 신고는 아직 읽지 않아서 처리 전으로 남는다
        $newReport = ConversationReport::factory()->for($this->conversation)->create(['trainer_id' => $this->kimMinsu->id]);
        $handleReports(['last_report_id' => $reports[0]['id']])->assertStatus(200);

        $this->assertEquals([$newReport->id], $this->conversation->reports()->whereNull('handled_at')->pluck('id')->all());
        // 먼저 처리한 신고의 처리 시각과 다른 대화의 신고는 그대로다
        $this->assertEquals($handledAt, $oldReport->fresh()->handled_at);
        $this->assertNull($otherReport->fresh()->handled_at);

        $handleReports(['last_report_id' => $newReport->id])->assertStatus(200);
        $handleReports(['last_report_id' => $newReport->id])->assertStatus(403)->assertJsonPath('message', '처리할 신고가 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 담당자가_상세를_처음_연_시각을_최초_확인_시각으로_남긴다()
    {
        $report = ConversationReport::factory()->for($this->conversation)->create(['user_id' => $this->user->id]);
        $url = "/api/admin/conversations/{$this->conversation->id}";

        $this->actingAs($this->admin, 'admin');
        // 담당자가 아닐 때 본 것은 남기지 않는다
        $this->json('get', "{$url}?opened=1")->assertStatus(200)->assertJsonPath('data.reports.0.first_checked_at', null);
        $this->assertNull($report->fresh()->first_checked_at);

        $this->json('patch', "{$url}/assignee", ['admin_id' => $this->admin->id])->assertStatus(200);
        // 목록이 요약을 받는 요청은 남기지 않는다
        $this->json('get', $url)->assertStatus(200)->assertJsonPath('data.reports.0.first_checked_at', null);
        $this->assertNull($report->fresh()->first_checked_at);

        $this->json('get', "{$url}?opened=1")->assertStatus(200);
        $checkedAt = $report->fresh()->first_checked_at;
        $this->assertNotNull($checkedAt);

        $this->travel(1)->days();
        $this->json('get', "{$url}?opened=1")->assertStatus(200)->assertJsonPath('data.reports.0.first_checked_at', $checkedAt);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처리_전_긴급_신고가_있는_대화를_정렬과_상관없이_먼저_보여_준다()
    {
        $urgent = $this->conversation;
        $urgent->forceFill(['created_at' => now()->subDay()])->save();
        $normal = $this->createConversation(null, $this->kimMinsu);
        ConversationReport::factory()->for($urgent)->create(['user_id' => $this->user->id, 'reason' => ConversationReportReason::FRAUD]);
        ConversationReport::factory()->for($normal)->create(['user_id' => $this->user->id, 'reason' => ConversationReportReason::SPAM]);

        $this->actingAs($this->admin, 'admin');
        foreach ([[], ['order_by' => 'created_at', 'order_direction' => 'desc']] as $query) {
            $rows = $this->json('get', '/api/admin/conversations', $query)->assertStatus(200)->json('data');
            $this->assertEquals([[$urgent->id, true], [$normal->id, false]], collect($rows)->map(fn (array $row) => [$row['id'], $row['is_urgent']])->all());
        }
        $this->json('get', "/api/admin/conversations/{$urgent->id}")->assertJsonPath('data.is_urgent', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 신고_내용은_회원과_트레이너_대화_응답에_없다()
    {
        ConversationReport::factory()->for($this->conversation)->create(['trainer_id' => $this->kimMinsu->id]);

        $this->json('get', "/api/conversations/{$this->conversation->id}")->assertStatus(200)
            ->assertJsonMissingPath('data.reports')->assertJsonMissingPath('data.report_count')->assertJsonMissingPath('data.pending_report_count');
        $this->json('patch', "/api/admin/conversations/{$this->conversation->id}/reports/handle")->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조치_결과를_적어_처리하면_신고한_사람에게_알리고_이의제기_건은_답을_적어야_한다()
    {
        $report = ConversationReport::factory()->for($this->conversation)->create(['user_id' => $this->user->id]);
        ConversationReport::factory()->for($this->conversation)->create(['user_id' => $this->user->id]);
        $url = "/api/admin/conversations/{$this->conversation->id}";
        $this->actingAs($this->admin, 'admin');
        $this->json('patch', "{$url}/assignee", ['admin_id' => $this->admin->id])->assertStatus(200);
        $handle = fn (array $data = []) => $this->json('patch', "{$url}/reports/handle", ['last_report_id' => ConversationReport::query()->max('id'), ...$data]);

        $handle(['result_message' => str_repeat('가', ConversationReport::RESULT_MAX_LENGTH + 1)])->assertStatus(422);
        $handle(['result_message' => '확인하고 조치했습니다.'])->assertStatus(200);

        $this->assertEquals('확인하고 조치했습니다.', $report->fresh()->result_message);
        $this->assertNotNull($report->fresh()->result_notified_at);
        $this->assertEquals([[NotificationType::REPORT_RESULT, $this->user->id]], Notification::query()->get()->map(fn (Notification $notification) => [$notification->type, $notification->account_id])->all());

        // 이의제기가 들어오면 다시 처리 전이 되고, 답은 처음 안내를 남긴 채 따로 적는다
        $report->refresh()->update(['appealed_at' => now()->format('Y-m-d H:i:s'), 'appeal_reason' => '다시 확인해 주세요.', 'handled_at' => null]);
        // 이의제기를 보지 못한 화면에서는 처리할 수 없다
        $handle(['result_message' => '다시 확인했습니다.'])->assertStatus(403)->assertJsonPath('message', ConversationReport::UNSEEN_APPEAL_MESSAGE);
        $seen = ['appealed_report_ids' => [$report->id]];
        $handle($seen)->assertStatus(403)->assertJsonPath('message', ConversationReport::APPEAL_ANSWER_REQUIRED_MESSAGE);
        $handle([...$seen, 'result_message' => '다시 확인했습니다.'])->assertStatus(200);

        $this->assertEquals(['확인하고 조치했습니다.', '다시 확인했습니다.'], [$report->fresh()->result_message, $report->fresh()->appeal_result_message]);
        $this->assertNotNull($report->fresh()->handled_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화_구간을_고르고_사유를_직접_적어_신고한다()
    {
        $send = fn (string $at) => $this->travelTo($at, fn () => $this->conversation->messages()->create([
            'sender_type' => $this->user->getMorphClass(), 'sender_id' => $this->user->id, 'type' => 'TEXT', 'body' => '안녕하세요',
        ]));
        [$first, , $last] = [$send('2027-01-04 10:00:00'), $send('2027-01-04 10:01:00'), $send('2027-01-04 10:02:00')];
        $this->actingAs($this->kimMinsu);
        $url = "/api/trainer/conversations/{$this->conversation->id}/reports";

        // 화면은 FormData 로 보내 숫자도 문자열이다
        $this->post($url, ['reason' => ConversationReportReason::ABUSE, 'detail' => '반복해서 모욕했어요', 'first_message_id' => "{$last->id}", 'last_message_id' => "{$first->id}"], ['Accept' => 'application/json'])->assertStatus(200);

        $report = ConversationReport::query()->sole();
        $this->assertEquals(
            ['반복해서 모욕했어요', '2027-01-04 10:00:00', '2027-01-04 10:02:00', 3],
            [$report->detail, $report->range_started_at, $report->range_ended_at, (int) $report->range_message_count],
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_대화의_메시지로는_구간을_정할_수_없다()
    {
        $other = $this->createOwnerTrainerConversation($this->kimMinsu)->messages()->create([
            'sender_type' => $this->kimMinsu->getMorphClass(), 'sender_id' => $this->kimMinsu->id, 'type' => 'TEXT', 'body' => '대표님',
        ]);
        $this->actingAs($this->kimMinsu);

        $this->json('post', "/api/trainer/conversations/{$this->conversation->id}/reports", ['reason' => ConversationReportReason::ABUSE, 'first_message_id' => $other->id, 'last_message_id' => $other->id])
            ->assertStatus(403)->assertJsonPath('message', ConversationReport::WRONG_RANGE_MESSAGE);
        $this->assertSame(0, ConversationReport::query()->count());
    }
}
