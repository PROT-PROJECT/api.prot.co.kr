<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\TrainerUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BaseTestCase;

class TrainerDirectLessonTest extends BaseTestCase
{
    use RefreshDatabase;

    public function test_trainer_registers_a_lesson_until_bookable_count_runs_out(): void
    {
        $trainerUser = TrainerUser::factory()->create();
        $trainer = $trainerUser->trainer;
        $member = $trainerUser->centerUser;
        $trainer->update(['center_id' => $member->center_id]);
        CenterTrainer::factory()->create(['center_id' => $member->center_id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        $ticket = PtTicket::factory()->create([
            'center_id' => $member->center_id, 'center_user_id' => $member->id, 'trainer_id' => $trainer->id,
            'lesson_count' => 1, 'started_on' => today()->toDateString(), 'expired_on' => today()->addMonth()->toDateString(),
        ]);
        $url = "/api/trainer/users/{$member->id}/direct-lesson";
        $payload = ['pt_ticket_id' => $ticket->id, 'scheduled_started_at' => today()->addDay()->format('Y-m-d') . ' 10:00:00', 'memo' => '스쿼트'];

        $this->actingAs($trainer)->json('get', $url)->assertOk()->assertJsonPath('data.tickets.0.bookable_count', 1);
        $this->actingAs($trainer)->json('post', $url, $payload)->assertOk();
        $this->assertSame('스쿼트', Lesson::query()->sole()->memo);

        $this->actingAs($trainer)->json('post', $url, $payload)->assertJsonPath('message', Lesson::OVERLAPPING_MESSAGE);
        $payload['scheduled_started_at'] = today()->addDays(2)->format('Y-m-d') . ' 10:00:00';
        $this->actingAs($trainer)->json('post', $url, $payload)->assertJsonPath('message', PtBooking::NO_REMAINING_MESSAGE);
        $this->assertSame(1, Lesson::query()->count());

        // 회차를 다 잡은 이용권도 목록에 남고, 취소하면 회차가 돌아온다
        $this->actingAs($trainer)->json('get', $url)->assertJsonPath('data.tickets.0.bookable_count', 0);
        $this->actingAs($trainer)->json('delete', '/api/trainer/lessons/' . Lesson::query()->sole()->id . '/direct')->assertOk();
        $this->actingAs($trainer)->json('get', $url)->assertJsonPath('data.tickets.0.bookable_count', 1);

        // 오늘 끝나는 이용권도 목록에 남는다
        $ticket->update(['expired_on' => today()->toDateString()]);
        $this->actingAs($trainer)->json('get', $url)->assertJsonCount(1, 'data.tickets');
    }
}
