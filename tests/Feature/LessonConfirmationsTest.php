<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonConfirmStatus;
use App\Enums\LessonStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\BaseTestCase;

// 수업 확인, 자동 완료, 노쇼, 회차 복구
class LessonConfirmationsTest extends BaseTestCase
{
    private Owner $boss;

    private Center $center;

    private Trainer $trainer;

    private User $member;

    private PtTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-05-20 15:00:00');
        $this->owner = Owner::factory()->create();
        $this->center = Center::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $this->center->id]);
        $this->trainer = Trainer::factory()->create(['center_id' => $this->center->id]);
        CenterTrainer::query()->create(['center_id' => $this->center->id, 'trainer_id' => $this->trainer->id, 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => '2026-01-01']);
        $this->user = User::factory()->create(['center_id' => $this->center->id]);
        $centerUser = CenterUser::factory()->create(['center_id' => $this->center->id, 'user_id' => $this->user->id]);
        $this->ticket = PtTicket::factory()->create(['center_id' => $this->center->id, 'center_user_id' => $centerUser->id, 'trainer_id' => $this->trainer->id, 'lesson_count' => 10]);
    }

    private function createLesson(string $status = LessonStatus::SCHEDULED, int $round = 1): Lesson
    {
        return Lesson::factory()->create([
            'center_id' => $this->center->id,
            'center_user_id' => $this->ticket->center_user_id,
            'trainer_id' => $this->trainer->id,
            'pt_ticket_id' => $this->ticket->id,
            'round' => $round,
            'status' => $status,
            'scheduled_started_at' => '2026-05-20 14:00:00',
            'scheduled_ended_at' => '2026-05-20 15:00:00',
        ]);
    }

    private function counts(): array
    {
        $ticket = $this->ticket->fresh();

        return [$ticket->getDeductedCount(), $ticket->getRemainingCount()];
    }

    #[Test]
    public function 끝난_수업은_회원이_확인해야_차감되고_확인_전에도_예약_횟수에는_잡힌다()
    {
        $lesson = $this->createLesson();
        $lesson->update(['status' => LessonStatus::COMPLETED]);

        $this->assertSame(LessonConfirmStatus::PENDING, $lesson->member_confirm_status);
        $this->assertSame([0, 9], $this->counts());

        $this->actingAs($this->user)->json('get', '/api/lesson-confirmations')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->json('patch', "/api/lessons/{$lesson->id}/confirmation", ['is_received' => true])->assertStatus(200);
        $this->assertSame([1, 9], $this->counts());

        // 두 번은 안 되고, 자동 완료가 회원의 답을 덮지 않는다
        $this->json('patch', "/api/lessons/{$lesson->id}/confirmation", ['is_received' => false])->assertStatus(403);
        $this->travel(3)->days();
        $this->artisan('lessons:auto-confirm')->assertSuccessful();
        $this->assertSame(LessonConfirmStatus::CONFIRMED, $lesson->fresh()->member_confirm_status);
    }

    #[Test]
    public function 일지가_도착한_뒤_기한이_지나면_자동_완료한다()
    {
        $lesson = $this->createLesson();
        $lesson->update(['status' => LessonStatus::COMPLETED]);

        // 일지를 보내지 않으면 아무리 지나도 자동 완료하지 않는다
        $this->travel(3)->days();
        $this->artisan('lessons:auto-confirm');
        $this->assertSame(LessonConfirmStatus::PENDING, $lesson->fresh()->member_confirm_status);
        $this->assertNull($lesson->fresh()->member_confirm_due_at);

        $lesson->journal()->create(['review' => '고생하셨어요.', 'written_at' => now()->format('Y-m-d H:i:s')]);

        $this->travel(23)->hours();
        $this->artisan('lessons:auto-confirm');
        $this->assertSame(LessonConfirmStatus::PENDING, $lesson->fresh()->member_confirm_status);

        $this->travel(1)->hours();
        $this->artisan('lessons:auto-confirm');
        $this->assertSame(LessonConfirmStatus::AUTO_CONFIRMED, $lesson->fresh()->member_confirm_status);
        $this->assertNotNull($lesson->fresh()->auto_confirmed_at);
        $this->assertSame([1, 9], $this->counts());
    }

    #[Test]
    public function 받지_않았다고_하면_보류하고_센터가_차감하지_않으면_회차가_돌아온다()
    {
        $lesson = $this->createLesson();
        $lesson->update(['status' => LessonStatus::COMPLETED]);
        $later = $this->createLesson(LessonStatus::SCHEDULED, 2);

        $this->actingAs($this->user)->json('patch', "/api/lessons/{$lesson->id}/confirmation", ['is_received' => false])->assertStatus(200);
        $this->assertSame([0, 8], $this->counts());

        $this->actingAs($this->owner)->json('get', '/api/owner/lesson-confirmations')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->json('patch', "/api/owner/lessons/{$lesson->id}/confirmation", ['is_deducted' => false])->assertStatus(200);
        $this->assertSame([0, 9], $this->counts());
        $this->assertSame(1, $later->fresh()->round);
    }

    #[Test]
    public function 노쇼는_차감하고_트레이너는_사유를_남겨_한_번만_복구한다()
    {
        $lesson = $this->createLesson();
        $this->actingAs($this->trainer)->withHeader(Center::REQUEST_HEADER, $this->center->id);

        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/no-show")->assertStatus(200);
        $this->assertSame([1, 9], $this->counts());
        $this->json('get', '/api/trainer/lesson-confirmations')->assertStatus(200)->assertJsonPath('data.0.is_restorable', 1);

        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/restore", [])->assertStatus(422);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/restore", ['reason' => '병원 진료'])->assertStatus(200);
        $this->assertSame([0, 10], $this->counts());
        $this->assertSame(10, $this->ticket->fresh()->lesson_count);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/restore", ['reason' => '또'])->assertStatus(403);
    }

    #[Test]
    public function 복구를_허용하지_않은_이용권은_복구할_수_없다()
    {
        $this->ticket->update(['is_restorable' => false]);
        $lesson = $this->createLesson();
        $this->actingAs($this->trainer)->withHeader(Center::REQUEST_HEADER, $this->center->id);

        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/no-show")->assertStatus(200);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/restore", ['reason' => '사정'])->assertStatus(403);
        $this->assertSame([1, 9], $this->counts());
    }

    #[Test]
    public function 복구_표시는_회원이_동의한_취소_규정_변경을_따른다()
    {
        $this->ticket->update(['is_restorable' => false, 'cancel_change' => ['is_agreed' => 1, 'is_restorable' => 1, 'cancel_policy' => null, 'cancel_hours' => null, 'effective_on' => today()->toDateString()]]);
        $lesson = $this->createLesson();
        $this->actingAs($this->trainer)->withHeader(Center::REQUEST_HEADER, $this->center->id);

        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/no-show")->assertStatus(200);
        $this->json('get', '/api/trainer/lesson-confirmations')->assertStatus(200)->assertJsonPath('data.0.is_restorable', 1);
    }

    #[Test]
    public function 앱과_연결되지_않은_회원은_확인_없이_바로_차감한다()
    {
        CenterUser::query()->whereKey($this->ticket->center_user_id)->update(['user_id' => null]);
        $lesson = $this->createLesson();
        $lesson->update(['status' => LessonStatus::COMPLETED]);

        $this->assertNull($lesson->fresh()->member_confirm_status);
        $this->assertSame([1, 9], $this->counts());
    }

    #[Test]
    public function 기한을_줄여도_이미_요청한_수업의_마감은_그대로다()
    {
        $lesson = $this->createLesson();
        $lesson->update(['status' => LessonStatus::COMPLETED]);
        $this->center->update(['lesson_confirm_hours' => 1]);

        $this->travel(2)->hours();
        $this->artisan('lessons:auto-confirm');
        $this->assertSame(LessonConfirmStatus::PENDING, $lesson->fresh()->member_confirm_status);
    }

    #[Test]
    public function 정산을_마감한_수업은_트레이너가_복구할_수_없다()
    {
        $lesson = $this->createLesson();
        $this->actingAs($this->trainer)->withHeader(Center::REQUEST_HEADER, $this->center->id);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/no-show")->assertStatus(200);
        DB::table('settlement_items')->insert(['lesson_id' => $lesson->id, 'center_id' => $this->center->id, 'trainer_id' => $this->trainer->id, 'month' => '2026-05', 'price' => 1000, 'lesson_count' => 10, 'pay_rate' => 50, 'owner_id' => $this->owner->id, 'closed_at' => '2026-06-05 00:00:00']);

        $this->json('get', '/api/trainer/lesson-confirmations')->assertStatus(200)->assertJsonPath('data.0.is_restorable', 0);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/restore", ['reason' => '사정'])->assertStatus(403)->assertJsonPath('message', '정산을 마감한 수업은 복구할 수 없습니다.');
        $this->assertSame([1, 9], $this->counts());
    }

    #[Test]
    public function 기한_후_취소는_노쇼_없이_차감하고_지난_예정_수업만_받는다()
    {
        $lesson = $this->createLesson();
        $future = $this->createLesson(LessonStatus::SCHEDULED, 2);
        $future->update(['scheduled_started_at' => '2026-05-21 14:00:00', 'scheduled_ended_at' => '2026-05-21 15:00:00']);
        $this->actingAs($this->trainer)->withHeader(Center::REQUEST_HEADER, $this->center->id);

        $this->json('patch', "/api/trainer/lessons/{$future->id}/late-cancel")->assertStatus(403);
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/late-cancel")->assertStatus(200);

        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 1, 'is_no_show' => 0]);
        $this->assertDatabaseHas('notifications', ['type' => 'LESSON_CANCELED', 'account_id' => $this->user->id]);
        $this->assertSame(1, $this->ticket->fresh()->getDeductedCount());
    }
}
