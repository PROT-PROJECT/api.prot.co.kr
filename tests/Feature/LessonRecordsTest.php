<?php

namespace Tests\Feature;

use App\Enums\LessonRecordStatus;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonJournalSet;
use App\Models\Message;
use App\Models\Notification;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

class LessonRecordsTest extends BaseTestCase
{
    use CreatesLessons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
    }

    private function getRecords(array $query = [])
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lesson-records', $query);
    }

    private function confirmLesson(Lesson $lesson, string $startedAt, string $endedAt)
    {
        return $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lesson-records/{$lesson->id}/confirm", ['started_at' => $startedAt, 'ended_at' => $endedAt]);
    }

    private function saveJournal(Lesson $lesson, string $review)
    {
        return $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => $review, 'send' => 0]);
    }

    private function sendJournal(Lesson $lesson)
    {
        return $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/send");
    }

    private function addJournalExercises(Lesson $lesson, array $exercises)
    {
        return $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/exercises", [
            'exercises' => collect($exercises)->map(fn (array $sets, string $exerciseKey) => [
                'exercise_id' => $this->exercises[$exerciseKey]->id,
                'sets' => collect($sets)->map(fn (array $set) => ['weight' => $set[0], 'reps' => $set[1]])->all(),
            ])->values()->all(),
        ]);
    }

    private function toJournalExerciseRows(array $journal): array
    {
        return collect($journal['exercises'])->map(fn (array $journalExercise) => [
            $journalExercise['exercise']['name'],
            $journalExercise['routine_exercise_id'] !== null,
            collect($journalExercise['sets'])->map(fn (array $set) => [$set['weight'], $set['reps']])->all(),
        ])->all();
    }

    private function createCompletedLessonAt(string $scheduledStartedAt, ?CenterUser $centerUser = null): Lesson
    {
        return $this->createLesson([
            'scheduled_started_at' => $scheduledStartedAt,
            'started_at' => $scheduledStartedAt,
            'ended_at' => Carbon::parse($scheduledStartedAt)->addMinutes(58)->format('Y-m-d H:i:s'),
            'status' => LessonStatus::COMPLETED,
        ], $centerUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지난_수업_기록은_시작하지_않고_지난_수업과_일지를_저장하지_않은_끝난_수업이다()
    {
        $missedToday = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $endingNow = $this->createLesson(['scheduled_started_at' => '2026-05-12 17:50:00'], $this->parkJiyoung);
        $missedYesterday = $this->createLesson(['scheduled_started_at' => '2026-05-11 19:00:00']);
        $unwritten = $this->createCompletedLessonAt('2026-05-12 10:00:00', $this->parkJiyoung);
        $drafted = $this->createCompletedLessonAt('2026-05-11 10:00:00');
        $drafted->journal()->create()->drafts()->create(['content' => ['review' => '런지 자세를 다시 보기', 'exercises' => []]]);

        $this->createCompletedLessonAt('2026-05-10 10:00:00')->journal()->create(['review' => '저장한 일지', 'saved_at' => '2026-05-10 11:30:00']);
        $this->createCompletedLessonAt('2026-05-09 10:00:00')->journal()->create(['review' => '보낸 일지', 'saved_at' => '2026-05-09 11:30:00', 'written_at' => '2026-05-09 11:30:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:30:00', 'started_at' => '2026-05-12 18:30:00', 'status' => LessonStatus::IN_PROGRESS], $this->parkJiyoung);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 12:00:00', 'status' => LessonStatus::CANCELED]);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 13:00:00'], null, $this->parkJungho);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 11:00:00'], CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']));

        $records = collect($this->getRecords()->assertStatus(200)->json('data'));

        $this->assertEquals(
            [
                [$endingNow->id, LessonRecordStatus::UNCONFIRMED, '박지영'],
                [$missedToday->id, LessonRecordStatus::UNCONFIRMED, '이지훈'],
                [$unwritten->id, LessonRecordStatus::UNWRITTEN, '박지영'],
                [$missedYesterday->id, LessonRecordStatus::UNCONFIRMED, '이지훈'],
                [$drafted->id, LessonRecordStatus::DRAFTED, '이지훈'],
            ],
            $records->map(fn (array $record) => [$record['id'], $record['record_status'], $record['center_user']['name']])->all(),
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_시작하지_않고_지난_수업을_진행했다고_확인하고_실제_수업_시간을_남길_수_있다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);

        $this->confirmLesson($lesson, '14:05', '15:05')
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::COMPLETED)
            ->assertJsonPath('data.started_at', '2026-05-12 14:05:00')
            ->assertJsonPath('data.ended_at', '2026-05-12 15:05:00')
            ->assertJsonPath('data.confirmed_at', '2026-05-12 18:50:00')
            ->assertJsonPath('data.journal.saved_at', null)
            ->assertJsonPath('data.journal.written_at', null);

        $this->assertEquals([[$lesson->id, LessonRecordStatus::UNWRITTEN]], collect($this->getRecords()->json('data'))->map(fn (array $record) => [$record['id'], $record['record_status']])->all());
        $this->assertEquals(0, Message::query()->where('type', MessageType::LESSON_ENDED)->count());
        $this->assertEquals(0, Notification::query()->count());

        $this->travel(5)->minutes();
        $this->confirmLesson($lesson, '14:10', '15:00')
            ->assertStatus(200)
            ->assertJsonPath('data.started_at', '2026-05-12 14:10:00')
            ->assertJsonPath('data.ended_at', '2026-05-12 15:00:00')
            ->assertJsonPath('data.confirmed_at', '2026-05-12 18:50:00');
        $this->assertEquals(1, $lesson->journal()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 진행_확인한_수업은_넣은_시각이_수업_시간이라_지난_시작의_멈춘_시간을_비운다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00', 'started_at' => '2026-05-12 14:00:00', 'paused_seconds' => 600]);

        $this->confirmLesson($lesson, '14:05', '15:05')
            ->assertStatus(200)
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.duration_minutes', 60);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => null, 'paused_seconds' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 진행_확인은_시작하지_않고_지난_수업만_받고_아직_지나지_않은_시간은_받지_않는다()
    {
        $missedLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 17:00:00']);

        $this->confirmLesson($missedLesson, '17:30', '17:00')->assertStatus(422)->assertJsonValidationErrors('ended_at');
        $this->confirmLesson($missedLesson, '5pm', '18:00')->assertStatus(422)->assertJsonValidationErrors('started_at');

        $this->confirmLesson($missedLesson, '18:00', '19:00')->assertStatus(403)->assertJsonPath('message', '아직 지나지 않은 시간은 넣을 수 없습니다.');
        $this->assertEquals(LessonStatus::SCHEDULED, $missedLesson->refresh()->status);

        $upcomingLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);
        $completedLesson = $this->createCompletedLessonAt('2026-05-12 10:00:00');

        foreach ([$upcomingLesson, $completedLesson] as $lesson) {
            $this->confirmLesson($lesson, '10:00', '11:00')->assertStatus(403)->assertJsonPath('message', Lesson::NOT_CONFIRMABLE_MESSAGE);
        }

        $otherTrainerLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 13:00:00'], null, $this->parkJungho);
        $this->confirmLesson($otherTrainerLesson, '13:00', '14:00')->assertStatus(403)->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지난_수업_일지는_저장만_하고_회원에게는_따로_보낸다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->confirmLesson($lesson, '14:05', '15:05')->assertStatus(200);

        $this->saveJournal($lesson, '레그 프레스 3세트를 진행했어요.')
            ->assertStatus(200)
            ->assertJsonPath('data.journal.review', '레그 프레스 3세트를 진행했어요.')
            ->assertJsonPath('data.journal.saved_at', '2026-05-12 18:50:00')
            ->assertJsonPath('data.journal.written_at', null);

        $this->assertCount(0, $this->getRecords()->json('data'));
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(403)->assertJsonPath('message', '아직 수업일지가 작성되지 않았어요.');
        $this->assertEquals(0, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());

        $this->confirmLesson($lesson, '14:00', '15:00')->assertStatus(200);

        $this->travel(10)->minutes();
        $this->sendJournal($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.journal.saved_at', '2026-05-12 18:50:00')
            ->assertJsonPath('data.journal.written_at', '2026-05-12 19:00:00');

        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(200)->assertJsonPath('data.journal.review', '레그 프레스 3세트를 진행했어요.');
        $this->assertEquals($lesson->id, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->sole()->lesson_id);
        $this->assertTrue(Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->sole()->account->is($this->user));

        $this->sendJournal($lesson)->assertStatus(403)->assertJsonPath('message', '이미 회원에게 보낸 수업일지입니다.');
        $this->confirmLesson($lesson, '14:05', '15:05')->assertStatus(403)->assertJsonPath('message', Lesson::NOT_CONFIRMABLE_MESSAGE);
        $this->assertEquals(1, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());

        $this->saveJournal($lesson, '무릎 정렬을 잘 유지했어요.')->assertStatus(200)->assertJsonPath('data.journal.written_at', '2026-05-12 19:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자정에_끝난_수업은_끝나는_시각을_24시로_확인한다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-11 23:00:00']);

        $this->confirmLesson($lesson, '23:00', '24:00')
            ->assertStatus(200)
            ->assertJsonPath('data.started_at', '2026-05-11 23:00:00')
            ->assertJsonPath('data.ended_at', '2026-05-12 00:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원에게_보내기_전에는_회원_수업_목록에_총평과_코멘트를_내리지_않는다()
    {
        $lesson = $this->createEndedLesson();
        $journalExercise = $lesson->journal->exercises()->ordered()->firstOrFail();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", [
            'review' => '스쿼트 폼이 많이 안정됐어요.',
            'exercises' => [['id' => $journalExercise->id, 'comment' => '무릎이 안쪽으로 모이지 않게']],
            'send' => 0,
        ])->assertStatus(200);

        $memberJournal = fn () => collect($this->actingAs($this->user)->json('get', '/api/lessons', ['status' => LessonStatus::COMPLETED])->assertStatus(200)->json('data'))->firstWhere('id', $lesson->id)['journal'];

        $journal = $memberJournal();
        $this->assertEquals([null, null, false], [$journal['review'], $journal['exercises'][0]['comment'], array_key_exists('saved_at', $journal)]);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.journal.review', '스쿼트 폼이 많이 안정됐어요.')
            ->assertJsonPath('data.journal.exercises.0.comment', '무릎이 안쪽으로 모이지 않게');

        $this->sendJournal($lesson)->assertStatus(200);

        $journal = $memberJournal();
        $this->assertEquals(['스쿼트 폼이 많이 안정됐어요.', '무릎이 안쪽으로 모이지 않게'], [$journal['review'], $journal['exercises'][0]['comment']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 보내기를_비워서_저장하면_작성완료처럼_보낸다()
    {
        $lesson = $this->createEndedLesson();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'send' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.written_at', '2026-05-12 19:58:00');
        $this->assertEquals(1, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 저장하지_않은_일지는_보낼_수_없다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->sendJournal($lesson)->assertStatus(403)->assertJsonPath('message', '저장한 수업일지만 보낼 수 있습니다.');

        $this->confirmLesson($lesson, '14:00', '15:00')->assertStatus(200);
        $this->sendJournal($lesson)->assertStatus(403)->assertJsonPath('message', '저장한 수업일지만 보낼 수 있습니다.');
        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 작성완료는_저장과_보내기를_한_번에_한다()
    {
        $lesson = $this->createEndedLesson();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.'])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.saved_at', '2026-05-12 19:58:00')
            ->assertJsonPath('data.journal.written_at', '2026-05-12 19:58:00');
        $this->assertEquals(1, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_확인한_지난_수업_일지에_운동과_세트를_추가할_수_있다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->confirmLesson($lesson, '14:00', '15:00')->assertStatus(200);

        $response = $this->addJournalExercises($lesson, ['squat' => [[60, 10], [62.5, 8]], 'lunge' => [[0, 12]]])->assertStatus(200);

        $this->assertEquals(
            [
                ['바벨 백 스쿼트', false, [[60, 10], [62.5, 8]]],
                ['덤벨 런지', false, [[0, 12]]],
            ],
            $this->toJournalExerciseRows($response->json('data.journal')),
        );
        $response->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 62.5, 'reps' => 8]);

        $this->addJournalExercises($lesson, ['legCurl' => [[30, 15]]])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.2.exercise.name', '레그 컬')
            ->assertJsonPath('data.journal.exercises.2.order', 3);

        $this->saveJournal($lesson, '하체 위주로 진행했어요.')->assertStatus(200);
        $this->addJournalExercises($lesson, ['calfRaise' => [[20, 20]]])->assertStatus(200)->assertJsonCount(4, 'data.journal.exercises');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 일지에_이미_있는_운동을_추가하면_그_운동_행에_세트를_더하고_고친_대표_기록을_비운다()
    {
        $lesson = $this->createEndedLesson();
        $squatRow = $lesson->journal->exercises()->ordered()->firstOrFail();
        $squatRow->sets()->create(['weight' => 80, 'reps' => 8]);
        $squatRow->update(['weight' => 90, 'reps' => 5]);

        $response = $this->addJournalExercises($lesson, ['squat' => [[100, 3]], 'romanian' => [[70, 10]]])->assertStatus(200);

        $rows = $this->toJournalExerciseRows($response->json('data.journal'));
        $this->assertCount(7, $rows);
        $this->assertEquals(['바벨 백 스쿼트', true, [[80, 8], [100, 3]]], $rows[0]);
        $this->assertEquals(['루마니안 데드리프트', false, [[70, 10]]], $rows[6]);
        $response->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 100, 'reps' => 3]);
        $this->assertEquals([null, null], [$squatRow->refresh()->weight, $squatRow->reps]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 일지가_없는_끝난_수업은_일지를_만들어_운동을_추가한다()
    {
        $lesson = $this->createCompletedLessonAt('2026-05-12 10:00:00');

        $this->addJournalExercises($lesson, ['legPress' => [[120, 12]]])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.saved_at', null)
            ->assertJsonPath('data.journal.exercises.0.exercise.name', '레그 프레스 45°');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운동_추가는_회원에게_보내기_전의_끝난_내_수업에만_한다()
    {
        $missedLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->addJournalExercises($missedLesson, ['squat' => [[60, 10]]])->assertStatus(403)->assertJsonPath('message', '끝난 수업에만 운동을 추가할 수 있습니다.');
        $this->assertNull($missedLesson->refresh()->journal);

        $startedLesson = $this->createStartedLesson(['scheduled_started_at' => '2026-05-12 18:30:00']);
        $journalRowCount = $startedLesson->journal->exercises()->count();
        $this->addJournalExercises($startedLesson, ['romanian' => [[60, 10]]])->assertStatus(403)->assertJsonPath('message', '끝난 수업에만 운동을 추가할 수 있습니다.');
        $this->assertEquals($journalRowCount, $startedLesson->journal->exercises()->count());

        $sentLesson = $this->createCompletedLessonAt('2026-05-11 10:00:00');
        $sentLesson->journal()->create(['review' => '보낸 일지', 'saved_at' => '2026-05-11 11:30:00', 'written_at' => '2026-05-11 11:30:00']);
        $this->addJournalExercises($sentLesson, ['squat' => [[60, 10]]])->assertStatus(403)->assertJsonPath('message', '이미 회원에게 보낸 수업일지입니다.');

        $otherTrainerLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 10:00:00', 'started_at' => '2026-05-12 10:00:00', 'ended_at' => '2026-05-12 10:58:00', 'status' => LessonStatus::COMPLETED], null, $this->parkJungho);
        $this->addJournalExercises($otherTrainerLesson, ['squat' => [[60, 10]]])->assertStatus(403)->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);

        $this->assertEquals(0, LessonJournalSet::query()->whereNull('routine_set_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운동_추가는_라이브러리에_있는_운동과_세트가_하나_이상인_운동만_받는다()
    {
        $lesson = $this->createCompletedLessonAt('2026-05-12 10:00:00');
        $this->exercises['romanian']->delete();

        $this->addJournalExercises($lesson, ['squat' => [[60, 10]], 'romanian' => [[60, 10]]])->assertStatus(403)->assertJsonPath('message', Exercise::MISSING_MESSAGE);
        $this->assertNull($lesson->refresh()->journal);

        $add = fn (array $exercises) => $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/exercises", ['exercises' => $exercises]);
        $squatId = $this->exercises['squat']->id;

        $add([])->assertStatus(422)->assertJsonValidationErrors('exercises');
        $add([['exercise_id' => $squatId, 'sets' => []]])->assertStatus(422)->assertJsonValidationErrors('exercises.0.sets');
        $add([['exercise_id' => $squatId, 'sets' => [['weight' => 1000, 'reps' => 10]]]])->assertStatus(422)->assertJsonValidationErrors('exercises.0.sets.0.weight');
        $add([['exercise_id' => $squatId, 'sets' => [['weight' => 60.25, 'reps' => 10]]]])->assertStatus(422)->assertJsonValidationErrors('exercises.0.sets.0.weight');
        $add([['exercise_id' => $squatId, 'sets' => [['weight' => 60, 'reps' => 1000]]]])->assertStatus(422)->assertJsonValidationErrors('exercises.0.sets.0.reps');
        $add([['exercise_id' => 'squat', 'sets' => [['weight' => 60, 'reps' => 10]]]])->assertStatus(422)->assertJsonValidationErrors('exercises.0.exercise_id');
        $add([['exercise_id' => $squatId, 'sets' => [['weight' => 60, 'reps' => 10]]], ['exercise_id' => $squatId, 'sets' => [['weight' => 60, 'reps' => 8]]]])->assertStatus(422)->assertJsonValidationErrors('exercises.1.exercise_id');
        $this->assertNull($lesson->refresh()->journal);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_시간이_지난_수업은_시작할_수_없다()
    {
        $missedLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 17:00:00']);

        $this->startLesson($missedLesson)->assertStatus(403)->assertJsonPath('message', Lesson::START_MISSED_MESSAGE);
        $this->assertEquals(LessonStatus::SCHEDULED, $missedLesson->refresh()->status);

        $lateLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:30:00']);
        $this->startLesson($lateLesson)->assertStatus(200);
    }
}
