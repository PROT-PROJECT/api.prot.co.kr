<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\Lesson;
use Database\Seeders\DatabaseSeeder;
use Tests\BaseTestCase;

class UnsentJournalsTest extends BaseTestCase
{
    public function test_only_completed_lessons_without_a_sent_journal_are_counted(): void
    {
        $this->seed(DatabaseSeeder::class);

        $lesson = Lesson::query()->where('status', LessonStatus::COMPLETED)->whereHas('journal', fn ($query) => $query->whereNotNull('written_at'))->firstOrFail();
        $date = substr((string) $lesson->scheduled_started_at, 0, 10);
        $trainer = $lesson->trainer;
        $count = fn () => $this->actingAs($trainer, 'trainer')
            ->withHeader('X-Center-Id', (string) $lesson->center_id)
            ->json('get', "/api/trainer/lessons?unsent_from={$date}&unsent_to={$date}")
            ->assertOk()
            ->json("unsent.{$date}") ?? 0;

        $before = $count();

        // 저장만 한 일지는 미발송이다
        $lesson->journal->update(['written_at' => null, 'saved_at' => now()]);
        $this->assertSame($before + 1, $count());

        // 취소한 수업은 세지 않는다
        $lesson->update(['status' => LessonStatus::CANCELED]);
        $this->assertSame($before, $count());
    }
}
