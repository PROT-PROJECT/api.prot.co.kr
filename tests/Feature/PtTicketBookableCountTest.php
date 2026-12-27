<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\TrainerUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BaseTestCase;

class PtTicketBookableCountTest extends BaseTestCase
{
    use RefreshDatabase;

    public function test_fully_booked_ticket_is_still_current_with_zero_bookable(): void
    {
        $trainerUser = TrainerUser::factory()->create();
        $member = $trainerUser->centerUser;
        $member->user->update(['center_id' => $member->center_id]);
        $ticket = PtTicket::factory()->create([
            'center_id' => $member->center_id, 'center_user_id' => $member->id, 'trainer_id' => $trainerUser->trainer_id,
            'lesson_count' => 1, 'started_on' => today()->toDateString(), 'expired_on' => today()->addMonth()->toDateString(),
        ]);

        $this->actingAs($member->user)->json('get', '/api/pt-tickets/current')->assertJsonPath('data.bookable_count', 1);

        Lesson::factory()->create([
            'center_id' => $member->center_id, 'center_user_id' => $member->id, 'pt_ticket_id' => $ticket->id, 'trainer_id' => $trainerUser->trainer_id,
            'round' => 1, 'status' => LessonStatus::SCHEDULED, 'scheduled_started_at' => today()->addDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->actingAs($member->user)->json('get', '/api/pt-tickets/current')->assertJsonPath('data.bookable_count', 0);
    }

    public function test_ticket_with_remaining_comes_before_fully_booked_one(): void
    {
        $trainerUser = TrainerUser::factory()->create();
        $member = $trainerUser->centerUser;
        $member->user->update(['center_id' => $member->center_id]);
        $attributes = ['center_id' => $member->center_id, 'center_user_id' => $member->id, 'trainer_id' => $trainerUser->trainer_id, 'started_on' => today()->toDateString()];
        $booked = PtTicket::factory()->create([...$attributes, 'lesson_count' => 1, 'expired_on' => today()->addWeek()->toDateString()]);
        $renewed = PtTicket::factory()->create([...$attributes, 'lesson_count' => 10, 'expired_on' => today()->addMonth()->toDateString()]);
        Lesson::factory()->create([
            'center_id' => $member->center_id, 'center_user_id' => $member->id, 'pt_ticket_id' => $booked->id, 'trainer_id' => $trainerUser->trainer_id,
            'round' => 1, 'status' => LessonStatus::SCHEDULED, 'scheduled_started_at' => today()->addDay()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDay()->setTime(11, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->actingAs($member->user)->json('get', '/api/pt-tickets/current')
            ->assertJsonPath('data.id', $renewed->id)
            ->assertJsonPath('data.bookable_count', 10);
    }
}
