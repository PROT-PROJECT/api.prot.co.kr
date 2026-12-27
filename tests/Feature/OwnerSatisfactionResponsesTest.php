<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BaseTestCase;

class OwnerSatisfactionResponsesTest extends BaseTestCase
{
    use RefreshDatabase;

    public function test_owner_sees_only_own_center_responses(): void
    {
        $centerTrainer = CenterTrainer::factory()->create();
        $owner = $centerTrainer->center->owner;
        $owner->update(['center_id' => $centerTrainer->center_id]);
        $lesson = Lesson::factory()->create(['center_id' => $centerTrainer->center_id, 'trainer_id' => $centerTrainer->trainer_id, 'status' => LessonStatus::COMPLETED]);
        $lesson->forceFill(['satisfaction' => 'DISLIKE', 'satisfaction_opinion' => '아쉬워요'])->saveQuietly();
        $url = "/api/owner/center-trainers/{$centerTrainer->id}/satisfaction-responses";

        $this->actingAs($owner)->json('get', $url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.opinion', '아쉬워요');

        $other = CenterTrainer::factory()->create();
        $this->actingAs($owner)->json('get', "/api/owner/center-trainers/{$other->id}/satisfaction-responses")->assertStatus(403);
    }
}
