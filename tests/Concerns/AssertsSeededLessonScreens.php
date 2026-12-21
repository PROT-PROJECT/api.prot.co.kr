<?php

namespace Tests\Concerns;

use App\Enums\BodyPart;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\RoutineDifficulty;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use App\Models\LessonJournalSet;
use App\Models\Notification;
use App\Models\Routine;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Support\Collection;

trait AssertsSeededLessonScreens
{
    private function getSeededLessonTrainer(): Trainer
    {
        return Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
    }

    private function getSeededGangnamCenterUser(string $name): CenterUser
    {
        return CenterUser::query()->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)->where('name', $name)->sole();
    }

    private function getSeededTodayLesson(string $userName): Lesson
    {
        return Lesson::query()
            ->where('center_user_id', $this->getSeededGangnamCenterUser($userName)->id)
            ->where('trainer_id', $this->getSeededLessonTrainer()->id)
            ->scheduledOn(today()->toDateString())
            ->sole();
    }

    private function getSeededLeeJihoonPastLessons(): Collection
    {
        return Lesson::query()
            ->where('center_user_id', $this->getSeededGangnamCenterUser('이지훈')->id)
            ->where('trainer_id', $this->getSeededLessonTrainer()->id)
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->take(count(TestSeeder::LEE_JIHOON_PAST_JOURNALS))
            ->get();
    }

    private static function toSeoulTime(string $dateTime): string
    {
        return Carbon::parse($dateTime)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    protected function assertKimMinsuAllSchedule(): void
    {
        $kimMinsu = $this->getSeededLessonTrainer();
        $response = $this->actingAs($kimMinsu)->json('get', '/api/trainer/lessons', ['date' => today()->toDateString(), 'per_page' => 20])->assertStatus(200);
        $rows = collect($response->json('data'))->keyBy(fn (array $row) => Carbon::parse($row['scheduled_started_at'])->format('H:i'));

        $this->assertEquals(TestSeeder::KIM_MINSU_TODAY_LESSONS, $rows->map(fn (array $row) => $row['center_user']['name'])->all());

        $this->assertEquals([LessonStatus::IN_PROGRESS, BodyPart::LOWER, null], [$rows['19:00']['status'], $rows['19:00']['journal']['body_part'], $rows['19:00']['journal']['written_at']]);
        $this->assertEquals([LessonStatus::SCHEDULED, 1, null], [$rows['14:00']['status'], $rows['14:00']['round'], $rows['14:00']['journal']]);

        $parkJiyoung = $rows['08:00'];
        if ($parkJiyoung['status'] === LessonStatus::COMPLETED) {
            $this->assertEquals(BodyPart::UPPER, $parkJiyoung['journal']['body_part']);
            $this->assertNotNull($parkJiyoung['journal']['written_at']);
        } else {
            $this->assertEquals([LessonStatus::SCHEDULED, null], [$parkJiyoung['status'], $parkJiyoung['journal']]);
        }

        $leeSumin = $rows['10:00'];
        if ($leeSumin['status'] === LessonStatus::COMPLETED) {
            $this->assertEquals([BodyPart::FULL_BODY, null], [$leeSumin['journal']['body_part'], $leeSumin['journal']['written_at']]);
        } else {
            $this->assertEquals([LessonStatus::SCHEDULED, null], [$leeSumin['status'], $leeSumin['journal']]);
        }

        $completedCount = $rows->where('status', LessonStatus::COMPLETED)->count();
        $this->assertEquals(['total' => 8, 'completed' => $completedCount, 'scheduled' => 8 - $completedCount], $response->json('counts'));

        $todayLessons = Lesson::query()->scheduledOn(today()->toDateString());
        $this->assertTrue($todayLessons->clone()->where('trainer_id', $kimMinsu->id)->where('status', LessonStatus::CANCELED)->exists());
        $this->assertTrue($todayLessons->clone()->where('trainer_id', $kimMinsu->id)->where('center_id', Center::query()->where('name', '짐무드 선릉점')->firstOrFail()->id)->exists());
        $this->assertTrue($todayLessons->clone()->where('trainer_id', '!=', $kimMinsu->id)->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)->notCanceled()->exists());
    }

    protected function assertSeolleungLessonOutsideAvailabilities(): void
    {
        $kimMinsu = $this->getSeededLessonTrainer();
        $lesson = Lesson::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('center_id', Center::query()->where('name', '짐무드 선릉점')->firstOrFail()->id)
            ->scheduledOn(today()->toDateString())
            ->sole();
        $startTime = Carbon::parse($lesson->scheduled_started_at)->format('H:i');
        $endTime = Carbon::parse($lesson->scheduled_ended_at)->format('H:i');

        $overlappingCells = collect(Availability::getWeekCells(Availability::query()->where('trainer_id', $kimMinsu->id), Weekday::getMonday(today())))
            ->where('date', today()->toDateString())
            ->filter(fn (array $cell) => $startTime < $cell['end_time'] && $cell['start_time'] < $endTime)
            ->values();

        $this->assertCount(0, $overlappingCells, "{$startTime} ~ {$endTime} " . $overlappingCells->toJson());
    }

    protected function assertLeeJihoonLessonInProgress(): void
    {
        $lesson = $this->getSeededTodayLesson('이지훈');
        $data = $this->actingAs($this->getSeededLessonTrainer())->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        $lastEndedAt = Lesson::query()->where('trainer_id', $lesson->trainer_id)->where('status', LessonStatus::COMPLETED)->scheduledOn(today()->toDateString())->max('ended_at');
        $expectedStartedAt = now()->subSeconds(TestSeeder::IN_PROGRESS_LESSON_SECONDS)->max(today())->max(Carbon::parse($lastEndedAt ?? today()));
        $this->assertEquals([LessonStatus::IN_PROGRESS, $expectedStartedAt->format('Y-m-d H:i:s'), null, null], [$data['status'], $data['started_at'], $data['ended_at'], $data['memo']]);

        $routine = $data['journal']['routine'];
        $this->assertEquals(['하체 집중 루틴', RoutineDifficulty::ADVANCED], [$routine['title'], $routine['difficulty']]);
        $this->assertEquals(TestSeeder::FOCUSED_LOWER_EXERCISES, collect($data['journal']['exercises'])->pluck('exercise.name')->all());
        $this->assertEquals(TestSeeder::IN_PROGRESS_LESSON_SET_COUNTS, collect($data['journal']['exercises'])->map(fn (array $exercise) => count($exercise['sets']))->all());

        $legCurlThirdSet = $routine['routine_exercises'][2]['routine_sets'][2];
        $this->assertEquals(['레그 컬', 3, 80, 8], [$routine['routine_exercises'][2]['exercise']['name'], $legCurlThirdSet['order'], $legCurlThirdSet['weight'], $legCurlThirdSet['reps']]);
        $this->assertEquals([$legCurlThirdSet['id'], 3], [$data['journal']['current_routine_set_id'], $data['journal']['drafts_count']]);
    }

    protected function assertLeeJihoonLessonDrafts(): void
    {
        $lesson = $this->getSeededTodayLesson('이지훈');
        $rows = collect($this->actingAs($this->getSeededLessonTrainer())->json('get', "/api/trainer/lessons/{$lesson->id}/journal-drafts")->assertStatus(200)->assertJsonPath('meta.total', 3)->json('data'));

        $this->assertEquals(
            [['바벨 백 스쿼트', "척추 중립이 잘 되지 않음,\n골반이 너무 빠짐"], ['바벨 백 스쿼트', '3세트까지 기록, 80kg 8회'], ['레그 프레스 45°', '세트 구성 메모 저장']],
            $rows->map(fn (array $row) => [$row['exercise_name'], $row['summary']])->all()
        );

        $startedAt = Carbon::parse($lesson->started_at);
        $this->assertEquals(
            collect(TestSeeder::IN_PROGRESS_LESSON_DRAFTS)->reverse()->map(fn (array $draft) => now()->subSeconds($draft[0])->max($startedAt)->format('Y-m-d H:i:s'))->values()->all(),
            $rows->map(fn (array $row) => self::toSeoulTime($row['created_at']))->all()
        );
    }

    protected function assertLeeJihoonMyPt(): void
    {
        $leeJihoon = User::query()->findOrFail($this->getSeededGangnamCenterUser('이지훈')->user_id);
        $this->actingAs($leeJihoon);

        $upcoming = collect($this->json('get', '/api/lessons', ['status' => LessonStatus::SCHEDULED, 'per_page' => 20])->assertStatus(200)->json('data'));
        $startedAts = $upcoming->pluck('scheduled_started_at');
        $this->assertEquals($startedAts->sort()->values()->all(), $startedAts->all());
        $this->assertTrue($startedAts->every(fn (string $startedAt) => $startedAt >= today()->format('Y-m-d H:i:s')));
        $this->assertEquals(['스트롱핏 강남점'], $upcoming->pluck('center.name')->unique()->values()->all());

        $today = $upcoming->firstWhere('id', $this->getSeededTodayLesson('이지훈')->id);
        $this->assertEquals([LessonStatus::IN_PROGRESS, '김민수', BodyPart::LOWER], [$today['status'], $today['trainer']['name'], $today['journal']['body_part']]);
        $this->assertEquals(TestSeeder::FOCUSED_LOWER_EXERCISES, collect($today['journal']['exercises'])->pluck('exercise.name')->all());
        $this->json('get', '/api/lessons', ['status' => LessonStatus::SCHEDULED, 'per_page' => 1])->assertStatus(200)->assertJsonPath('data.0.id', $upcoming->first()['id']);

        $past = collect($this->json('get', '/api/lessons', ['status' => LessonStatus::COMPLETED, 'per_page' => 50])->assertStatus(200)->json('data'))
            ->where('trainer.name', '김민수')
            ->take(count(TestSeeder::LEE_JIHOON_PAST_JOURNALS))
            ->values();

        $this->assertEquals(TestSeeder::LEE_JIHOON_PAST_LESSON_MINUTES, $past->pluck('duration_minutes')->all());
        $this->assertEquals([BodyPart::LOWER, BodyPart::BACK, BodyPart::CHEST, BodyPart::LOWER], $past->pluck('journal.body_part')->all());
        $this->assertEquals(
            collect(TestSeeder::LEE_JIHOON_PAST_JOURNALS)->map(fn (array $journal) => array_keys($journal[3]))->all(),
            $past->map(fn (array $row) => collect($row['journal']['exercises'])->pluck('exercise.name')->all())->all()
        );
        $this->assertEquals(['스트롱핏 강남점'], $past->pluck('center.name')->unique()->values()->all());
    }

    protected function assertLeeJihoonJournal(): void
    {
        $lesson = $this->getSeededLeeJihoonPastLessons()->first();
        $leeJihoon = User::query()->findOrFail($this->getSeededGangnamCenterUser('이지훈')->user_id);
        $data = $this->actingAs($leeJihoon)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(200)->json('data');
        [, , $review, $records] = TestSeeder::LEE_JIHOON_PAST_JOURNALS[0];

        $this->assertEquals(['김민수', 58, $review], [$data['trainer']['name'], $data['duration_minutes'], $data['journal']['review']]);
        $this->assertEquals(Carbon::parse($lesson->ended_at)->addMinutes(30)->format('Y-m-d H:i:s'), $data['journal']['written_at']);
        $this->assertEquals(
            collect($records)->map(fn (array $record, string $exerciseName) => [$exerciseName, $record[0], ['weight' => 80, 'reps' => 8]])->values()->all(),
            collect($data['journal']['exercises'])->map(fn (array $exercise) => [$exercise['exercise']['name'], $exercise['comment'], $exercise['best_set']])->all()
        );
    }

    protected function assertLeeJihoonPtHistory(): void
    {
        $kimMinsu = $this->getSeededLessonTrainer();
        $leeJihoon = $this->getSeededGangnamCenterUser('이지훈');
        $rows = collect($this->actingAs($kimMinsu)->json('get', '/api/trainer/lessons', ['center_user_id' => $leeJihoon->id, 'status' => LessonStatus::COMPLETED, 'per_page' => 3])->assertStatus(200)->json('data'));

        $this->assertEquals([6840, 5210, 3420], $rows->pluck('journal.total_volume')->all());

        foreach ($this->getSeededLeeJihoonPastLessons()->slice(1) as $lesson) {
            $journal = $this->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200)->json('data.journal');
            $this->assertTrue(Routine::onlyTrashed()->whereKey($journal['routine_id'])->exists());
            $this->assertEquals($journal['body_part'], $journal['routine']['body_part']);
            $this->assertNotNull($journal['routine']['title']);
        }
    }

    protected function assertSeededJournalNotifications(): void
    {
        $written = Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->sole();
        $conversation = $written->notifiable;
        $this->assertInstanceOf(Conversation::class, $conversation);
        $this->assertEquals(['수업일지가 도착했어요', '김민수 트레이너가 수업일지를 보냈어요.'], [$written->title, $written->message]);
        $this->assertEquals([$this->getSeededGangnamCenterUser('이지훈')->id, $this->getSeededLessonTrainer()->id], [$conversation->center_user_id, $conversation->trainer_id]);
        $card = $conversation->messages()->where('type', MessageType::JOURNAL_ARRIVED)->sole();
        $this->assertEquals($written->created_at->format('Y-m-d H:i:s'), $card->created_at->format('Y-m-d H:i:s'));
        $journal = LessonJournal::query()->where('lesson_id', $card->lesson_id)->sole();
        $this->assertEquals($this->getSeededGangnamCenterUser('이지훈')->id, $journal->lesson->center_user_id);
        $this->assertTrue($journal->written_at <= $written->created_at->format('Y-m-d H:i:s'));

        $missing = Notification::query()->where('type', NotificationType::JOURNAL_MISSING)->sole();
        $lesson = $missing->notifiable;
        $this->assertInstanceOf(Lesson::class, $lesson);
        $this->assertEquals([LessonStatus::COMPLETED, $this->getSeededLessonTrainer()->id], [$lesson->status, $lesson->trainer_id]);
        $this->assertTrue($lesson->ended_at <= $missing->created_at->copy()->subDay()->format('Y-m-d H:i:s'));
        $this->assertNull($lesson->journal?->written_at);
    }

    protected function assertNoLessonRecordFromNow(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->assertEquals(0, Lesson::query()->where('status', LessonStatus::IN_PROGRESS)->where('started_at', '>=', $now)->count());

        LessonJournal::query()->with('lesson')->get()->each(function (LessonJournal $journal) use ($now) {
            $lesson = $journal->lesson;

            $this->assertContains($lesson->status, [LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED]);
            $this->assertEquals($lesson->started_at, $journal->created_at->format('Y-m-d H:i:s'));
            $this->assertTrue($journal->written_at === null || ($journal->written_at >= $lesson->ended_at && $journal->written_at < $now));
        });

        LessonJournalSet::query()->with('lessonJournalExercise.lessonJournal.lesson')->get()->each(function (LessonJournalSet $set) use ($now) {
            $lesson = $set->lessonJournalExercise->lessonJournal->lesson;
            $completedAt = $set->created_at->format('Y-m-d H:i:s');

            $this->assertTrue($completedAt >= $lesson->started_at && $completedAt < ($lesson->ended_at ?? $now));
        });

        LessonJournalDraft::query()->with('lessonJournal.lesson')->get()->each(function (LessonJournalDraft $draft) use ($now) {
            $savedAt = $draft->created_at->format('Y-m-d H:i:s');

            $this->assertTrue($savedAt >= $draft->lessonJournal->lesson->started_at && $savedAt < $now);
        });

        $overlaps = Lesson::query()
            ->whereIn('status', [LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED])
            ->orderBy('started_at')
            ->orderBy('id')
            ->get(['id', 'trainer_id', 'started_at', 'ended_at'])
            ->groupBy('trainer_id')
            ->flatMap(function (Collection $lessons) use ($now) {
                $sortedLessons = $lessons->values();

                return $sortedLessons->slice(1)
                    ->filter(fn (Lesson $lesson, int $index) => $lesson->started_at < ($sortedLessons[$index - 1]->ended_at ?? $now))
                    ->pluck('id');
            });
        $this->assertCount(0, $overlaps, $overlaps->toJson());
    }
}
