<?php

namespace Tests\Concerns;

use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Collection;

trait CreatesTrainers
{
    protected function createTrainer(string $name, array $statuses, array $profile = []): Trainer
    {
        $trainer = Trainer::factory()->create(['name' => $name, 'center_id' => array_key_first($statuses)]);

        foreach ($statuses as $centerId => $status) {
            CenterTrainer::factory()->create(['center_id' => $centerId, 'trainer_id' => $trainer->id, 'status' => $status]);
        }

        if ($profile !== []) {
            $trainer->trainerProfile->update($profile);
        }

        return $trainer;
    }

    protected function createWeeklyAvailability(Trainer $trainer, Center $center, string $day, string $startTime, string $endTime): Availability
    {
        return Availability::factory()->at($day, $startTime, $endTime)->create([
            'trainer_id' => $trainer->id,
            'center_id' => $center->id,
            'started_on' => Weekday::getDateInWeek($day, today())->toDateString(),
            'ended_on' => today()->addWeeks(8)->toDateString(),
        ]);
    }

    protected function createReviews(Trainer $trainer, CenterUser $centerUser, int $count, array $attributes = []): Collection
    {
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'lesson_count' => max(10, $count)]);

        return collect(range(1, $count))->map(function (int $round) use ($ptTicket, $attributes) {
            $lesson = Lesson::factory()->for($ptTicket)->completed()->create(['round' => $round]);

            return Review::factory()->create(['lesson_id' => $lesson->id, ...$attributes]);
        });
    }

    protected function createReview(Trainer $trainer, CenterUser $centerUser, array $attributes = []): Review
    {
        return $this->createReviews($trainer, $centerUser, 1, $attributes)->first();
    }

    protected function createSatisfactions(Trainer $trainer, CenterUser $centerUser, int $count, string $satisfaction): Collection
    {
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'lesson_count' => max(10, $count)]);

        return collect(range(1, $count))->map(fn (int $round) => Lesson::factory()->for($ptTicket)->completed()->create([
            'round' => $round,
            'satisfaction' => $satisfaction,
            'satisfaction_responded_at' => now()->format('Y-m-d H:i:s'),
        ]));
    }

    protected function createCenterUser(int $centerId, string $name): CenterUser
    {
        return CenterUser::factory()->create([
            'center_id' => $centerId,
            'user_id' => User::factory()->create(['name' => $name, 'center_id' => $centerId])->id,
        ]);
    }
}
