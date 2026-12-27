<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BaseTestCase;

class AvailabilityScopeTest extends BaseTestCase
{
    use RefreshDatabase;

    public function test_cut_keeps_other_occurrences(): void
    {
        $availability = Availability::factory()->create(['day' => 'MON', 'repeat_type' => 'WEEKLY', 'started_on' => '2026-05-04', 'ended_on' => '2026-06-29']);

        $availability->cutAt(Carbon::parse('2026-05-18'), true);

        $rows = Availability::query()->orderBy('started_on')->get(['started_on', 'ended_on'])->toArray();
        $this->assertSame([['started_on' => '2026-05-04', 'ended_on' => '2026-05-17'], ['started_on' => '2026-05-25', 'ended_on' => '2026-06-29']], $rows);
    }

    public function test_trainer_edits_one_occurrence_only(): void
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['center_id' => $center->id]);
        CenterTrainer::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        $date = today()->addDays(7);
        $availability = Availability::factory()->create([
            'trainer_id' => $trainer->id, 'center_id' => $center->id, 'day' => Weekday::of($date), 'repeat_type' => 'WEEKLY',
            'start_time' => '09:00', 'end_time' => '12:00', 'started_on' => today()->toDateString(), 'ended_on' => today()->addDays(30)->toDateString(),
        ]);

        $this->actingAs($trainer)->json('patch', "/api/trainer/availabilities/{$availability->id}", [
            'day' => Weekday::of($date), 'start_time' => '13:00', 'end_time' => '15:00', 'repeat_type' => 'WEEKLY', 'slot_minutes' => 60,
            'ended_on' => today()->addDays(30)->toDateString(), 'notify_users' => 0, 'scope' => 'ONCE', 'occurrence_date' => $date->toDateString(),
        ])->assertOk();

        $this->assertSame(['09:00', '13:00', '09:00'], Availability::query()->orderBy('started_on')->pluck('start_time')->all());
    }

    public function test_following_occurrences_move_to_the_new_weekday(): void
    {
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create(['center_id' => $center->id]);
        CenterTrainer::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        $date = today()->addDays(7);
        $newDay = Weekday::of($date->copy()->addDay());
        $availability = Availability::factory()->create([
            'trainer_id' => $trainer->id, 'center_id' => $center->id, 'day' => Weekday::of($date), 'repeat_type' => 'WEEKLY',
            'start_time' => '09:00', 'end_time' => '12:00', 'started_on' => today()->toDateString(), 'ended_on' => today()->addDays(60)->toDateString(),
        ]);
        $payload = [
            'day' => $newDay, 'start_time' => '09:00', 'end_time' => '12:00', 'repeat_type' => 'WEEKLY', 'slot_minutes' => 60,
            'ended_on' => today()->addDays(60)->toDateString(), 'notify_users' => 0, 'occurrence_date' => $date->toDateString(),
        ];
        $url = "/api/trainer/availabilities/{$availability->id}";

        $this->actingAs($trainer)->json('patch', $url, [...$payload, 'scope' => 'ONCE'])->assertStatus(403);
        $this->actingAs($trainer)->json('patch', $url, [...$payload, 'scope' => 'FOLLOWING'])->assertOk();

        $this->assertSame($newDay, Availability::query()->orderByDesc('started_on')->value('day'));
    }
}
