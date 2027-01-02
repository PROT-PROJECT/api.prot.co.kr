<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\RoutineSetType;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;
use App\Models\Message;
use App\Models\Notification;
use App\Models\RoutineSet;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

/*
 * 08 수업과 수업일지의 수업일지(LessonJournal), 운동 행(LessonJournalExercise), 세트 기록(LessonJournalSet), 임시저장(LessonJournalDraft):
 * 수업 진행 중의 세트 완료, 수업일지 작성완료와 수정완료(15 수업일지 도착 알림), 임시저장과 임시저장 내역, 관리자 수업일지 API, 각 Resource.
 * 수업 시작, 메모, 종료와 수업 목록은 LessonsTest 가 본다
 */
class LessonJournalsTest extends BaseTestCase
{
    use CreatesLessons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
    }

    private function getLessonDetail(Lesson $lesson, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}");
    }

    private function writeJournal(Lesson $lesson, array $data, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", $data);
    }

    private function storeDraft(Lesson $lesson, array $data, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal-drafts", $data);
    }

    private function getDrafts(Lesson $lesson, array $query = [], ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}/journal-drafts", $query);
    }

    // 그 수업 일지의 운동 행 (순서대로)
    private function getJournalExercises(Lesson $lesson)
    {
        return $lesson->journal()->firstOrFail()->exercises()->ordered()->get();
    }

    // 작성 칸 값의 운동 행 코멘트 ([순서 번호 => 코멘트] 를 [{id, comment}] 로)
    private function exerciseForm(Lesson $lesson, array $comments): array
    {
        $exercises = $this->getJournalExercises($lesson);

        return collect($comments)->map(fn (?string $comment, int $index) => ['id' => $exercises[$index]->id, 'comment' => $comment])->values()->all();
    }

    // 루틴 세트 목표값 그대로 세트를 완료한다. 루틴 운동 order, 세트 order 순으로 $offset 번째부터 $count 세트다
    private function completeRoutineSets(Lesson $lesson, int $count, int $offset = 0): void
    {
        $this->routine->fresh()->getOrderedRoutineSets()->slice($offset, $count)->each(function (RoutineSet $routineSet) use ($lesson) {
            $this->travel(1)->minutes();
            $this->completeSet($lesson, $routineSet->id, ['weight' => (float) $routineSet->weight, 'reps' => $routineSet->reps])->assertStatus(200);
        });
    }

    /*
     * 끝난 수업의 일지를 팩토리로 만든다. $records 는 [운동 키 => 기록한 세트 [무게, 횟수] 목록] 이고 순서는 배열 순서다.
     * 세트 완료 시각은 수업 시작 뒤 1분씩이다
     */
    private function createJournalWithRecords(array $records, array $journalAttributes = [], ?Lesson $lesson = null): LessonJournal
    {
        $lesson ??= $this->createLesson([
            'scheduled_started_at' => '2026-05-12 08:00:00',
            'started_at' => '2026-05-12 08:00:00',
            'ended_at' => '2026-05-12 08:58:00',
            'status' => LessonStatus::COMPLETED,
        ]);
        $journal = LessonJournal::factory()->create(['lesson_id' => $lesson->id, ...$journalAttributes]);
        $completedAt = Carbon::parse($lesson->started_at ?? now());

        foreach (array_keys($records) as $index => $exerciseKey) {
            $exercise = LessonJournalExercise::factory()->create(['lesson_journal_id' => $journal->id, 'exercise_id' => $this->exercises[$exerciseKey]->id, 'order' => $index + 1]);

            foreach ($records[$exerciseKey] as [$weight, $reps]) {
                $completedAt->addMinute();
                LessonJournalSet::factory()->create(['lesson_journal_exercise_id' => $exercise->id, 'weight' => $weight, 'reps' => $reps, 'created_at' => $completedAt->copy(), 'updated_at' => $completedAt->copy()]);
            }
        }

        return $journal;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_세트를_완료하고_실제_무게와_횟수를_남길_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();

        $this->completeSet($lesson, $routineSetIds[0], ['weight' => 62.5, 'reps' => 11])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.0.sets.0.routine_set_id', $routineSetIds[0])
            ->assertJsonPath('data.journal.exercises.0.sets.0.weight', 62.5)
            ->assertJsonPath('data.journal.exercises.0.sets.0.reps', 11)
            // 다음 세트로 넘어간다
            ->assertJsonPath('data.journal.current_routine_set_id', $routineSetIds[1]);

        $squat = $this->getJournalExercises($lesson)[0];
        $this->assertDatabaseHas('lesson_journal_sets', ['lesson_journal_exercise_id' => $squat->id, 'routine_set_id' => $routineSetIds[0], 'weight' => 62.5, 'reps' => 11]);

        // 시작 뒤 루틴에 더한 운동은 일지 운동 행이 없어 세트를 완료할 때 그 일지 마지막 순서로 생긴다
        $form = $this->updateFormOf($this->routine);
        $form['routine_exercises'][] = ['exercise_id' => $this->exercises['romanian']->id, 'routine_sets' => [['type' => RoutineSetType::MAIN, 'weight' => 50, 'reps' => 8]]];
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);
        $romanianSet = RoutineSet::query()->whereHas('routineExercise', fn ($query) => $query->where('exercise_id', $this->exercises['romanian']->id))->sole();

        $this->completeSet($lesson, $romanianSet->id, ['weight' => 50, 'reps' => 8])->assertStatus(200);

        $romanian = $this->getJournalExercises($lesson)->last();
        $this->assertEquals([7, $this->exercises['romanian']->id, $romanianSet->routine_exercise_id], [$romanian->order, $romanian->exercise_id, $romanian->routine_exercise_id]);
        $this->assertEquals([[50.0, 8]], $romanian->sets()->get()->map(fn (LessonJournalSet $set) => [(float) $set->weight, $set->reps])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_중이_아닌_수업의_세트를_완료할_수_없다()
    {
        $scheduled = $this->createLesson();
        $ended = $this->createEndedLesson([], $this->parkJiyoung);

        foreach ([$scheduled, $ended] as $lesson) {
            $this->completeSet($lesson, $this->getRoutineSetIds()[0])->assertStatus(403)->assertJsonPath('message', '진행 중인 수업이 아닙니다.');
        }

        $this->assertEquals(0, LessonJournalSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_수업의_세트를_완료할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetId = $this->getRoutineSetIds()[0];

        $this->completeSet($lesson, $routineSetId, [], $this->parkJungho)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        // 지금 센터를 선릉점으로 바꾼 뒤에는 강남점 수업의 세트를 남길 수 없다
        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->completeSet($lesson, $routineSetId)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->assertEquals(0, LessonJournalSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업_루틴이_아닌_세트를_완료할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $otherRoutine = $this->createFocusedRoutine($this->leeJihoon, ['title' => '화요일 하체 데이']);

        foreach ([$this->getRoutineSetIds($otherRoutine)[0], 0] as $routineSetId) {
            $this->completeSet($lesson, $routineSetId)->assertStatus(403)->assertJsonPath('message', '이 루틴의 세트가 아닙니다.');
        }

        // 관리자가 진행 중 수업의 일지를 지웠으면 고른 루틴을 알 수 없어 세트를 남기지 않는다
        $lesson->journal->delete();
        $this->completeSet($lesson, $this->getRoutineSetIds()[0])->assertStatus(403)->assertJsonPath('message', '이 루틴의 세트가 아닙니다.');

        $this->assertEquals(0, LessonJournalSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이미_완료한_세트를_다시_완료할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetId = $this->getRoutineSetIds()[0];

        $this->completeSet($lesson, $routineSetId, ['weight' => 60, 'reps' => 12])->assertStatus(200);
        $this->completeSet($lesson, $routineSetId, ['weight' => 65, 'reps' => 8])->assertStatus(403)->assertJsonPath('message', '이미 완료한 세트입니다.');

        // 처음 남긴 값만 있다
        $this->assertEquals([[60.0, 12]], LessonJournalSet::query()->get()->map(fn (LessonJournalSet $set) => [(float) $set->weight, $set->reps])->all());

        /*
         * 두 요청이 동시에 오면 수업 행 lockForUpdate 로 줄을 세우고 unique (lesson_journal_exercise_id, routine_set_id) 가 마지막으로 막는다.
         * 테스트 DB 가 SQLite 라 동시 요청은 재현되지 않아 여기서는 DB 제약만 본다. MySQL 에서 같은 세트 완료 두 요청을 동시에 보내 하나만 남는지 확인한다
         */
        $this->expectException(QueryException::class);
        LessonJournalSet::query()->create(['lesson_journal_exercise_id' => $this->getJournalExercises($lesson)[0]->id, 'routine_set_id' => $routineSetId, 'weight' => 60, 'reps' => 12]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_범위를_넘는_값으로_세트를_남길_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();

        $invalidValues = [
            'routine_set_id' => [null, '첫 세트'],
            // 무게는 0 ~ 999.9kg 를 소수 첫째 자리까지 받는다 (정해야할것 09-D)
            'weight' => [null, -0.5, 1000, 62.55, '60kg'],
            'reps' => [null, -1, 1000, 8.5],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $this->completeSet($lesson, $routineSetIds[0], [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, LessonJournalSet::query()->count());

        // 맨몸(0kg), 끝 값은 받는다
        $this->completeSet($lesson, $routineSetIds[0], ['weight' => 0, 'reps' => 999])->assertStatus(200);
        $this->completeSet($lesson, $routineSetIds[1], ['weight' => 999.9, 'reps' => 0])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업_중에_루틴을_고쳐_남은_세트가_없어져도_수업은_끝나지_않는다()
    {
        // 수업은 트레이너가 수업 종료로 끝낸다 (회원 운동처럼 마지막 세트에서 끝나지 않는다). 남은 세트가 없으면 지금 세트가 null 이다
        $lesson = $this->createStartedLesson();
        $this->completeRoutineSets($lesson, 4);

        $form = $this->updateFormOf($this->routine);
        $form['routine_exercises'] = [$form['routine_exercises'][0]];
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);

        $this->getLessonDetail($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::IN_PROGRESS)
            ->assertJsonPath('data.journal.current_routine_set_id', null)
            // 일지 운동 행은 남고 지워진 루틴 운동을 가리키던 행은 routine_exercise_id 만 빈다
            ->assertJsonCount(6, 'data.journal.exercises')
            ->assertJsonPath('data.journal.exercises.1.routine_exercise_id', null);

        $this->endLesson($lesson)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::COMPLETED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지를_작성할_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $exercises = $this->getJournalExercises($lesson);
        // 보내지 않은 운동 행 코멘트는 그대로 둔다
        $exercises[2]->update(['comment' => '레그 컬은 다음 수업에']);

        $this->writeJournal($lesson, [
            'review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.',
            'exercises' => $this->exerciseForm($lesson, ['척추 중립 유지가 아직 어려워요.', '가동범위 많이 좋아졌어요 👍']),
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.review', '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.')
            ->assertJsonPath('data.journal.written_at', '2026-05-12 19:58:00')
            ->assertJsonPath('data.journal.exercises.0.comment', '척추 중립 유지가 아직 어려워요.')
            ->assertJsonPath('data.journal.exercises.1.comment', '가동범위 많이 좋아졌어요 👍')
            ->assertJsonPath('data.journal.exercises.2.comment', '레그 컬은 다음 수업에')
            ->assertJsonPath('data.journal.exercises.3.comment', null);

        // 회원과의 대화에 수업 트레이너가 보낸 수업일지 도착 카드가 들어가고, 회원 계정에 그 대화를 가리키는 수업일지 도착 알림 1행이 생긴다 (Figma 푸시 · 수업일지 도착 1:6587)
        $card = Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->sole();
        $conversation = $card->conversation;
        $this->assertEquals([$this->leeJihoon->id, $this->kimMinsu->id, $lesson->id, [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id]], [
            $conversation->center_user_id, $conversation->trainer_id, $card->lesson_id, [$card->sender_type, $card->sender_id],
        ]);
        $notification = Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->sole();
        $this->assertTrue($notification->account->is($this->user));
        $this->assertEquals(
            ['수업일지가 도착했어요', '김민수 트레이너가 수업일지를 보냈어요.', $conversation->getMorphClass(), $conversation->id],
            [$notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );

        // 관리자가 일지를 지운 수업은 운동 없이 다시 만든다
        $parkJiyoungLesson = $this->createEndedLesson([], $this->parkJiyoung);
        $parkJiyoungLesson->journal->delete();
        $this->writeJournal($parkJiyoungLesson, ['review' => '첫 수업 고생하셨어요.'])->assertStatus(200)->assertJsonCount(0, 'data.journal.exercises');
        $this->assertEquals(['첫 수업 고생하셨어요.', '2026-05-12 19:58:00'], [$parkJiyoungLesson->journal()->sole()->review, $parkJiyoungLesson->journal()->sole()->written_at]);
        $this->assertTrue(Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->latest('id')->firstOrFail()->account->is($this->other));

        // 앱과 이어지지 않은 회원(명부 user_id 가 빈)은 알림 없이 작성된다
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'name' => '송예진']);
        $unlinkedLesson = $this->createEndedLesson([], $unlinked);
        $this->writeJournal($unlinkedLesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(200);
        $this->assertNotNull($unlinkedLesson->journal()->sole()->written_at);
        $this->assertEquals(2, Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->count());
        $this->assertEquals(2, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지에서_운동별_대표_무게와_횟수를_고칠_수_있다()
    {
        // Figma 수정본 수업일지 · 작성(1:12240) 운동 행의 80kg | 8회 와 펼친 행의 무게 및 횟수 조절
        $journal = $this->createJournalWithRecords(['squat' => [[60, 12], [70, 10], [80, 8]], 'legPress' => [[100, 10]], 'legCurl' => []]);
        $lesson = $journal->lesson;
        [$squat, $legPress, $legCurl] = $journal->exercises()->ordered()->get()->all();

        $this->writeJournal($lesson, [
            'review' => '스쿼트 마지막 세트는 82.5kg 6회로 바로잡았어요.',
            'exercises' => [
                ['id' => $squat->id, 'comment' => null, 'weight' => 82.5, 'reps' => 6],
                // 고치지 않은 운동 행은 무게와 횟수를 보내지 않는다
                ['id' => $legPress->id, 'comment' => '가동범위 많이 좋아졌어요'],
                // 기록한 세트가 없는 운동도 대표 기록을 남긴다 (맨몸 0kg)
                ['id' => $legCurl->id, 'comment' => null, 'weight' => 0, 'reps' => 15],
            ],
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 82.5, 'reps' => 6])
            ->assertJsonPath('data.journal.exercises.1.best_set', ['weight' => 100, 'reps' => 10])
            ->assertJsonPath('data.journal.exercises.2.best_set', ['weight' => 0, 'reps' => 15]);

        // 수업 중 기록한 세트는 그대로다
        $this->assertEquals([[60.0, 12], [70.0, 10], [80.0, 8]], $squat->sets()->orderBy('id')->get()->map(fn (LessonJournalSet $set) => [(float) $set->weight, $set->reps])->all());
        $this->assertEquals([null, null], [$legPress->fresh()->weight, $legPress->fresh()->reps]);

        // 회원 수업일지 확인도 고친 값을 대표 기록으로 보인다
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 82.5, 'reps' => 6])
            ->assertJsonPath('data.journal.exercises.1.best_set', ['weight' => 100, 'reps' => 10]);

        // 다시 고치면 바뀐다
        $this->writeJournal($lesson, ['review' => '다시 고쳤어요.', 'exercises' => [['id' => $squat->id, 'comment' => null, 'weight' => 85, 'reps' => 5]]])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 85, 'reps' => 5]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_범위를_넘는_대표_무게와_횟수를_남길_수_없다()
    {
        $journal = $this->createJournalWithRecords(['squat' => [[80, 8]]]);
        $lesson = $journal->lesson;
        $squat = $journal->exercises()->sole();
        $write = fn (array $record) => $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.', 'exercises' => [['id' => $squat->id, 'comment' => null, ...$record]]]);

        foreach ([
            [['weight' => 80], 'exercises.0.reps'],
            [['reps' => 8], 'exercises.0.weight'],
            [['weight' => -5, 'reps' => 8], 'exercises.0.weight'],
            [['weight' => 1000, 'reps' => 8], 'exercises.0.weight'],
            [['weight' => 82.55, 'reps' => 8], 'exercises.0.weight'],
            [['weight' => 80, 'reps' => 1000], 'exercises.0.reps'],
            [['weight' => 80, 'reps' => 7.5], 'exercises.0.reps'],
        ] as [$record, $field]) {
            $write($record)->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->assertEquals([null, null, null], [$squat->fresh()->weight, $squat->fresh()->reps, $lesson->journal()->sole()->written_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_고친_대표_무게와_횟수를_임시저장할_수_있다()
    {
        $journal = $this->createJournalWithRecords(['squat' => [[80, 8]], 'legPress' => [[100, 10]]]);
        $lesson = $journal->lesson;
        [$squat, $legPress] = $journal->exercises()->ordered()->get()->all();
        $content = [
            'review' => null,
            'exercises' => [
                ['id' => $squat->id, 'comment' => null, 'weight' => 82.5, 'reps' => 6],
                ['id' => $legPress->id, 'comment' => null],
            ],
        ];

        // 총평과 코멘트가 비어도 고친 무게와 횟수가 있으면 저장하고, 내역 한 줄은 고친 운동 이름과 그 값이다
        $this->storeDraft($lesson, $content)
            ->assertStatus(200)
            ->assertJsonPath('data.content', $content)
            ->assertJsonPath('data.exercise_name', '바벨 백 스쿼트')
            ->assertJsonPath('data.summary', '82.5kg, 6회');

        // 일지의 대표 기록은 바꾸지 않는다
        $this->assertEquals([null, null], [$squat->fresh()->weight, $squat->fresh()->reps]);

        // 무게 0 은 맨몸이다
        $this->storeDraft($lesson, ['review' => null, 'exercises' => [['id' => $legPress->id, 'comment' => null, 'weight' => 0, 'reps' => 15]]])
            ->assertStatus(200)
            ->assertJsonPath('data.summary', '맨몸, 15회');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 고친_대표_기록이_있는_운동에_세트를_더_기록하면_세트로_다시_고른다()
    {
        // 관리자가 끝난 수업을 진행 중으로 되돌린 뒤처럼, 고친 대표 기록이 있는 운동 행에 세트를 더 기록한다
        $lesson = $this->createStartedLesson();
        $squat = $this->getJournalExercises($lesson)[0];
        $squat->update(['weight' => 50, 'reps' => 5]);
        $routineSetId = $this->routine->fresh()->getOrderedRoutineSets()->first()->id;

        $this->completeSet($lesson, $routineSetId, ['weight' => 62.5, 'reps' => 10])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.exercises.0.best_set', ['weight' => 62.5, 'reps' => 10]);
        $this->assertEquals([null, null], [$squat->fresh()->weight, $squat->fresh()->reps]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지를_고쳐도_작성일이_바뀌지_않는다()
    {
        $lesson = $this->createEndedLesson();
        $this->writeJournal($lesson, ['review' => '처음 쓴 총평', 'exercises' => $this->exerciseForm($lesson, ['처음 코멘트'])])->assertStatus(200);

        $this->travel(1)->days();

        $this->writeJournal($lesson, ['review' => '고친 총평', 'exercises' => $this->exerciseForm($lesson, ['고친 코멘트'])])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.review', '고친 총평')
            ->assertJsonPath('data.journal.exercises.0.comment', '고친 코멘트')
            // 작성자 줄 "5월 12일 작성" 은 처음 작성한 날이다
            ->assertJsonPath('data.journal.written_at', '2026-05-12 19:58:00');

        // 수업일지 도착 카드와 회원 알림은 다시 만들지 않는다
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->count());
        $this->assertEquals(1, Message::query()->where('type', MessageType::JOURNAL_ARRIVED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_종료하지_않은_수업의_일지를_작성할_수_없다()
    {
        $scheduled = $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung);
        $inProgress = $this->createStartedLesson();
        $canceled = $this->createLesson(['scheduled_started_at' => '2026-05-12 22:00:00', 'status' => LessonStatus::CANCELED]);

        foreach ([$scheduled, $inProgress, $canceled] as $lesson) {
            $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(403)->assertJsonPath('message', '수업을 종료한 뒤 일지를 작성할 수 있습니다.');
        }

        $this->assertEquals([null, null], [$inProgress->journal()->sole()->review, $inProgress->journal()->sole()->written_at]);
        $this->assertEquals(1, LessonJournal::query()->count());
        $this->assertEquals(0, Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업일지를_작성할_수_없다()
    {
        $lesson = $this->createEndedLesson();

        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.'], $this->parkJungho)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        // 지금 센터를 선릉점으로 바꾼 뒤에는 강남점 수업 일지를 쓸 수 없다
        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->assertNull($lesson->journal()->sole()->written_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_수업의_운동에_코멘트를_쓸_수_없다()
    {
        $lesson = $this->createEndedLesson();
        $parkJiyoungLesson = $this->createEndedLesson([], $this->parkJiyoung);
        $otherExercise = $this->getJournalExercises($parkJiyoungLesson)[0];

        $this->writeJournal($lesson, [
            'review' => '오늘 수고하셨어요.',
            'exercises' => [...$this->exerciseForm($lesson, ['내 수업 코멘트']), ['id' => $otherExercise->id, 'comment' => '다른 수업 코멘트']],
        ])->assertStatus(403)->assertJsonPath('message', '이 수업의 운동이 아닙니다.');

        // 아무것도 바뀌지 않는다
        $journal = $lesson->journal()->sole();
        $this->assertEquals([null, null], [$journal->review, $journal->written_at]);
        $this->assertEquals([null, null], [$this->getJournalExercises($lesson)[0]->comment, $otherExercise->fresh()->comment]);
        $this->assertEquals(0, Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일지가_없는_수업에_거부된_작성완료로_일지를_만들지_않는다()
    {
        // 관리자가 일지를 지운 수업에 예전 운동 행 id 를 보내면 거부하고 아무것도 바꾸지 않는다 (빈 일지가 남으면 정해야할것 08-I 다시 시작이 막힌다)
        $lesson = $this->createEndedLesson();
        $oldExerciseId = $this->getJournalExercises($lesson)[0]->id;
        $lesson->journal->delete();

        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.', 'exercises' => [['id' => $oldExerciseId, 'comment' => '예전 운동 코멘트']]])
            ->assertStatus(403)
            ->assertJsonPath('message', '이 수업의 운동이 아닙니다.');

        $this->assertEquals(0, LessonJournal::query()->where('lesson_id', $lesson->id)->count());
        $this->assertEquals(0, Notification::query()->where('type', NotificationType::JOURNAL_WRITTEN)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_총평_없이_수업일지를_작성할_수_없다()
    {
        $lesson = $this->createEndedLesson();
        $exerciseId = $this->getJournalExercises($lesson)[0]->id;

        $invalidValues = [
            'review' => [null, '', str_repeat('가', LessonJournal::REVIEW_MAX_LENGTH + 1)],
            'exercises.0.comment' => [str_repeat('가', LessonJournalExercise::COMMENT_MAX_LENGTH + 1)],
            'exercises.0.id' => [null],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $data = ['review' => '오늘 수고하셨어요.', 'exercises' => [['id' => $exerciseId, 'comment' => '코멘트']]];
                data_set($data, $field, $value);

                $this->writeJournal($lesson, $data)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertNull($lesson->journal()->sole()->written_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업일지_총평의_줄바꿈은_한_글자로_세고_LF_로_저장한다()
    {
        // 앱은 글을 multipart 로 보내서 브라우저가 줄바꿈(LF)을 CRLF 로 바꾼다. 화면은 줄바꿈을 한 글자로 세어 300자까지 받는다
        // 9글자와 줄바꿈 30줄이라 끝 줄바꿈을 지우면 화면 기준 299자, CRLF 로 세면 328자다
        $lesson = $this->createEndedLesson();
        $review = str_repeat("가나다라마바사아자\r\n", 30);

        $this->writeJournal($lesson, ['review' => $review])->assertStatus(200);

        $savedReview = $lesson->journal()->sole()->review;
        $this->assertEquals(rtrim(str_replace("\r\n", "\n", $review)), $savedReview);
        $this->assertEquals(299, mb_strlen($savedReview));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지에_외부_링크를_붙이고_지울_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $linkUrl = 'https://www.youtube.com/watch?v=office-stretching';

        $this->writeJournal($lesson, ['review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.', 'link_url' => $linkUrl])
            ->assertStatus(200)
            ->assertJsonPath('data.journal.link_url', $linkUrl);
        $this->assertEquals($linkUrl, $lesson->journal()->sole()->link_url);

        // 링크를 보내지 않는 저장(지난 수업 기록)은 붙인 링크를 그대로 둔다
        $this->writeJournal($lesson, ['review' => '총평만 고쳤어요.', 'send' => 0])->assertStatus(200)->assertJsonPath('data.journal.link_url', $linkUrl);

        // 빈 값을 보내면 지운다 (빈 글자는 미들웨어가 null 로 바꾼다)
        $this->writeJournal($lesson, ['review' => '링크는 다음에 보내드릴게요.', 'link_url' => ''])->assertStatus(200)->assertJsonPath('data.journal.link_url', null);
        $this->assertNull($lesson->journal()->sole()->link_url);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_http_https_가_아닌_외부_링크를_붙일_수_없다()
    {
        $lesson = $this->createEndedLesson();
        $invalidUrls = ['javascript:alert(1)', 'ftp://files.example.com/stretching.mp4', 'youtube.com/watch?v=office-stretching', 'https://' . str_repeat('a', LessonJournal::LINK_URL_MAX_LENGTH) . '.com'];

        foreach ($invalidUrls as $invalidUrl) {
            $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.', 'link_url' => $invalidUrl])->assertStatus(422)->assertJsonValidationErrors('link_url');
            $this->storeDraft($lesson, ['link_url' => $invalidUrl])->assertStatus(422)->assertJsonValidationErrors('link_url');
        }

        $this->assertEquals([null, null, 0], [$lesson->journal()->sole()->link_url, $lesson->journal()->sole()->written_at, LessonJournalDraft::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지를_임시저장할_수_있다()
    {
        // 진행 중 수업에서도 저장된다 (시트 예시가 수업 시간 안 19:21 ~ 19:42 이다)
        $lesson = $this->createStartedLesson();
        $content = ['review' => null, 'exercises' => $this->exerciseForm($lesson, ['척추 중립이 잘 되지 않음,\n골반이 너무 빠짐', null])];

        $this->storeDraft($lesson, $content)
            ->assertStatus(200)
            ->assertJsonPath('data.content', $content)
            ->assertJsonPath('data.exercise_name', '바벨 백 스쿼트');

        // 일지의 총평, 코멘트는 바꾸지 않는다
        $journal = $lesson->journal()->sole();
        $this->assertEquals([$content], $journal->drafts()->get()->pluck('content')->all());
        $this->assertEquals([null, null], [$journal->review, $this->getJournalExercises($lesson)[0]->comment]);

        // 끝난 수업에서도 저장되고 계속 쌓인다 (정해야할것 08-F)
        $this->travel(58)->minutes();
        $this->endLesson($lesson)->assertStatus(200);
        $this->storeDraft($lesson, ['review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.'])->assertStatus(200)->assertJsonPath('data.content.exercises', []);
        $this->assertEquals(2, $journal->drafts()->count());

        // 관리자가 일지를 지운 수업은 운동 없이 다시 만든다
        $journal->delete();
        $this->storeDraft($lesson, ['review' => '다시 쓰는 총평'])->assertStatus(200);
        $this->assertEquals([0, 1], [$lesson->journal()->sole()->exercises()->count(), $lesson->journal()->sole()->drafts()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_시작하지_않은_수업을_임시저장할_수_없다()
    {
        $scheduled = $this->createLesson();
        $canceled = $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00', 'status' => LessonStatus::CANCELED]);

        foreach ([$scheduled, $canceled] as $lesson) {
            $this->storeDraft($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(403)->assertJsonPath('message', '수업을 시작한 뒤 저장할 수 있습니다.');
        }

        $this->assertEquals([0, 0], [LessonJournal::query()->count(), LessonJournalDraft::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_수업을_임시저장할_수_없다()
    {
        $lesson = $this->createStartedLesson();

        $this->storeDraft($lesson, ['review' => '오늘 수고하셨어요.'], $this->parkJungho)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->storeDraft($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->assertEquals(0, LessonJournalDraft::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_수업의_운동으로_임시저장할_수_없다()
    {
        $lesson = $this->createEndedLesson();
        $parkJiyoungLesson = $this->createEndedLesson([], $this->parkJiyoung);

        $this->storeDraft($lesson, ['exercises' => [['id' => $this->getJournalExercises($parkJiyoungLesson)[0]->id, 'comment' => '다른 수업 코멘트']]])
            ->assertStatus(403)
            ->assertJsonPath('message', '이 수업의 운동이 아닙니다.');

        $this->assertEquals(0, LessonJournalDraft::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_빈_내용을_임시저장할_수_없다()
    {
        $lesson = $this->createStartedLesson();

        // 총평과 모든 코멘트가 비어 있다 (빈 글자는 미들웨어가 null 로 바꾼다)
        foreach ([[], ['review' => '', 'exercises' => $this->exerciseForm($lesson, [null, ''])]] as $data) {
            $this->storeDraft($lesson, $data)->assertStatus(403)->assertJsonPath('message', '저장할 내용이 없습니다.');
        }

        $this->storeDraft($lesson, ['review' => str_repeat('가', LessonJournal::REVIEW_MAX_LENGTH + 1)])->assertStatus(422)->assertJsonValidationErrors('review');
        $this->assertEquals(0, LessonJournalDraft::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_외부_링크만_임시저장할_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $linkUrl = 'https://www.youtube.com/watch?v=office-stretching';

        // 내역 시트 한 줄 요약은 링크 주소다
        $this->storeDraft($lesson, ['link_url' => $linkUrl])
            ->assertStatus(200)
            ->assertJsonPath('data.content.link_url', $linkUrl)
            ->assertJsonPath('data.exercise_name', null)
            ->assertJsonPath('data.summary', $linkUrl);

        // 일지의 링크는 바꾸지 않는다
        $this->assertNull($lesson->journal()->sole()->link_url);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일지가_없는_수업에_거부된_임시저장으로_일지를_만들지_않는다()
    {
        // 예전 운동 행 id, 빈 내용은 거부하고 일지를 만들지 않는다. 그래서 관리자가 수업을 예정으로 되돌리면 다시 시작할 수 있다 (정해야할것 08-I)
        $lesson = $this->createEndedLesson();
        $oldExerciseId = $this->getJournalExercises($lesson)[0]->id;
        $lesson->journal->delete();

        $rejections = [
            [['exercises' => [['id' => $oldExerciseId, 'comment' => '예전 운동 코멘트']]], '이 수업의 운동이 아닙니다.'],
            [['review' => null], '저장할 내용이 없습니다.'],
        ];
        foreach ($rejections as [$data, $message]) {
            $this->storeDraft($lesson, $data)->assertStatus(403)->assertJsonPath('message', $message);
        }

        $this->assertEquals([0, 0], [LessonJournal::query()->where('lesson_id', $lesson->id)->count(), LessonJournalDraft::query()->count()]);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::SCHEDULED,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200);
        $this->startLesson($lesson)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::IN_PROGRESS);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_임시저장_내역을_최근_순으로_조회할_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $draftIds = [];

        foreach (['19:21', '19:35', '19:42'] as $time) {
            $this->travelTo(Carbon::parse("2026-05-12 {$time}:00"));
            $draftIds[] = $this->storeDraft($lesson, ['review' => "{$time} 총평"])->assertStatus(200)->json('data.id');
        }

        $response = $this->getDrafts($lesson)->assertStatus(200)->assertJsonPath('meta.total', 3);
        $this->assertEquals(array_reverse($draftIds), collect($response->json('data'))->pluck('id')->all());
        $this->getDrafts($lesson, ['per_page' => 1])->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draftIds[2]);

        // 일지가 없는 수업(시작 전)은 빈 목록이다
        $this->getDrafts($this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung))->assertStatus(200)->assertJsonPath('meta.total', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_수업의_임시저장_내역을_조회할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $this->storeDraft($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(200);

        $this->getDrafts($lesson, [], $this->parkJungho)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->getDrafts($lesson)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_수업과_수업일지를_바꿀_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $this->completeRoutineSets($lesson, 1);
        $this->storeDraft($lesson, ['review' => '임시 총평'])->assertStatus(200);
        $journal = $lesson->journal()->sole();
        $exercise = $this->getJournalExercises($lesson)[0];
        $set = LessonJournalSet::query()->sole();
        $draft = LessonJournalDraft::query()->sole();

        $this->actingAs($this->admin, 'admin');

        // 수업의 회원, 트레이너, 상태는 수업 흐름과 관리자 수업 수정이 바꾼다. 일지의 작성일과 수업, 세트 기록, 임시저장은 트레이너가 남긴 값이다
        $rejections = [
            ["/api/admin/lessons/{$lesson->id}", ['status' => LessonStatus::COMPLETED], '수업은 수업 수정에서 바꿔 주세요.'],
            ["/api/admin/lessons/{$lesson->id}", ['trainer_id' => $this->parkJungho->id], '수업은 수업 수정에서 바꿔 주세요.'],
            ["/api/admin/lesson-journals/{$journal->id}", ['written_at' => null], '수업일지는 수정할 수 없습니다.'],
            ["/api/admin/lesson-journals/{$journal->id}", ['lesson_id' => $this->createLesson()->id], '수업일지는 수정할 수 없습니다.'],
            ["/api/admin/lesson-journal-exercises/{$exercise->id}", ['exercise_id' => $this->exercises['romanian']->id], '수업일지는 수정할 수 없습니다.'],
            ["/api/admin/lesson-journal-sets/{$set->id}", ['weight' => 200], '수업 세트 기록은 수정할 수 없습니다.'],
            ["/api/admin/lesson-journal-drafts/{$draft->id}", ['lesson_journal_id' => 1], '수업일지 임시저장은 수정할 수 없습니다.'],
        ];

        foreach ($rejections as [$modelUrl, $fields, $message]) {
            $this->json('patch', '/api/admin/update', ['model_url' => $modelUrl, ...$fields])->assertStatus(403)->assertJsonPath('message', $message);
        }

        $this->assertEquals([LessonStatus::IN_PROGRESS, $this->kimMinsu->id], [$lesson->fresh()->status, $lesson->fresh()->trainer_id]);
        $this->assertEquals([$lesson->id, $this->exercises['squat']->id, 60.0], [$journal->fresh()->lesson_id, $exercise->fresh()->exercise_id, (float) $set->fresh()->weight]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_순서_바꾸기로_수업일지_운동_순서를_바꿀_수_없다()
    {
        // 이웃을 일지로 묶지 않아 한 일지의 마지막 운동을 내리면 다른 일지의 운동과 자리가 바뀐다
        $lesson = $this->createStartedLesson();
        $last = $this->getJournalExercises($lesson)->last();
        $this->createJournalWithRecords(['squat' => []]);

        $this->actingAs($this->admin, 'admin')->json('patch', '/api/admin/sequence', ['model_url' => "/api/admin/lesson-journal-exercises/{$last->id}", 'direction' => 'down'])
            ->assertStatus(403)
            ->assertJsonPath('message', '수업일지의 운동 순서는 바꿀 수 없습니다.');

        $this->assertEquals(6, $last->fresh()->order);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_부위를_조회할_수_있다()
    {
        // 시작할 때의 루틴 부위다. 시작 뒤 루틴 부위를 고쳐도 지난 수업 부위가 바뀌지 않는다
        $lesson = $this->createStartedLesson();
        $this->routine->update(['body_part' => BodyPart::UPPER]);

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.body_part', BodyPart::LOWER)->assertJsonPath('data.journal.routine.body_part', BodyPart::UPPER);
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lessons')->assertJsonPath('data.0.journal.body_part', BodyPart::LOWER);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_오늘_총평을_조회할_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $this->writeJournal($lesson, ['review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.'])->assertStatus(200);

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.review', '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.');
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertJsonPath('data.journal.review', '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_외부_링크를_조회할_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $linkUrl = 'https://www.youtube.com/watch?v=office-stretching';

        // 저장만 하고 보내기 전에는 회원 경로에 비워서 내린다
        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.', 'link_url' => $linkUrl, 'send' => 0])->assertStatus(200);
        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.link_url', $linkUrl);
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertJsonPath('data.journal.link_url', null);

        $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/send")->assertStatus(200);
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertJsonPath('data.journal.link_url', $linkUrl);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_작성일을_조회할_수_있다()
    {
        // 작성 전에는 비어 있다 (전체 일정 행의 체크 표시가 없다)
        $lesson = $this->createEndedLesson();
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lessons')->assertJsonPath('data.0.journal.written_at', null);

        $this->travel(30)->minutes();
        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(200);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lessons')->assertJsonPath('data.0.journal.written_at', '2026-05-12 20:28:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업에_쓴_루틴을_조회할_수_있다()
    {
        // 트레이너 수업 상세의 수업 루틴에 운동(순서대로, 이름)과 세트(순서대로)가 있다. 관리자가 루틴을 지워도 남는다
        $lesson = $this->createStartedLesson();
        $this->routine->delete();

        $routine = $this->getLessonDetail($lesson)->assertStatus(200)->json('data.journal.routine');

        $this->assertEquals([$this->routine->id, '하체 집중 루틴'], [$routine['id'], $routine['title']]);
        $this->assertEquals(range(1, 6), collect($routine['routine_exercises'])->pluck('order')->all());
        $this->assertEquals('바벨 백 스쿼트', $routine['routine_exercises'][0]['exercise']['name']);
        $this->assertEquals([1, 2, 3, 4], collect($routine['routine_exercises'][0]['routine_sets'])->pluck('order')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_세트를_조회할_수_있다()
    {
        // 루틴 운동 order, 세트 order 순으로 기록이 없는 첫 세트다. 바벨 백 스쿼트, 레그 프레스 45° 4세트와 레그 컬 SET 1, 2 를 마치면 레그 컬 SET 3 이다
        $lesson = $this->createStartedLesson();
        $routineSets = $this->routine->fresh()->getOrderedRoutineSets();
        $this->completeRoutineSets($lesson, 10);

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.current_routine_set_id', $routineSets[10]->id);
        $this->assertEquals([$this->exercises['legCurl']->id, 3], [$routineSets[10]->routineExercise->exercise_id, $routineSets[10]->order]);

        // 모든 세트를 기록하면 null
        $this->completeRoutineSets($lesson, 14, 10);
        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.current_routine_set_id', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_임시저장_수를_조회할_수_있다()
    {
        $lesson = $this->createStartedLesson();

        foreach (range(1, 3) as $count) {
            $this->storeDraft($lesson, ['review' => "{$count}번째 총평"])->assertStatus(200);
        }

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.drafts_count', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_총_볼륨을_조회할_수_있다()
    {
        // 기록한 세트의 무게 x 횟수 합 (11 회원 상세 PT 내역 "총 6,840 kg"). 기록이 없으면 0
        $screenSets = [[60, 12], [70, 10], [80, 8], [80, 6]];
        $journal = $this->createJournalWithRecords(['squat' => $screenSets, 'legPress' => $screenSets, 'romanian' => [[50, 8], [60, 12], [80, 8]]]);
        $emptyLesson = $this->createLesson([
            'scheduled_started_at' => '2026-05-09 19:00:00',
            'started_at' => '2026-05-09 19:00:00',
            'ended_at' => '2026-05-09 20:02:00',
            'status' => LessonStatus::COMPLETED,
        ]);
        $this->createJournalWithRecords(['squat' => []], [], $emptyLesson);

        $rows = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lessons', ['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])->assertStatus(200)->json('data');

        $this->assertEquals([[$journal->lesson_id, 6840], [$emptyLesson->id, 0]], collect($rows)->map(fn (array $row) => [$row['id'], $row['journal']['total_volume']])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업을_시작하면_루틴_운동이_순서대로_옮겨진다()
    {
        $lesson = $this->createLesson();
        $routineExercises = $this->routine->routineExercises()->ordered()->get();

        $this->startLesson($lesson)->assertStatus(200);

        $journalExercises = $this->getJournalExercises($lesson);
        $this->assertCount(6, $journalExercises);
        $this->assertEquals($routineExercises->pluck('id')->all(), $journalExercises->pluck('routine_exercise_id')->all());
        $this->assertEquals($routineExercises->pluck('exercise_id')->all(), $journalExercises->pluck('exercise_id')->all());
        $this->assertEquals(range(1, 6), $journalExercises->pluck('order')->all());
        $this->assertEquals([null], $journalExercises->pluck('comment')->unique()->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동_이름을_조회할_수_있다()
    {
        // 관리자가 운동을 지워도 이름이 보인다 (exercise 관계가 withTrashed)
        $lesson = $this->createStartedLesson();
        $this->exercises['squat']->delete();

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.exercises.0.exercise.name', '바벨 백 스쿼트');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동_순서를_조회할_수_있다()
    {
        // order 작은 것부터 내려간다 (진행 중 화면 운동 번호). 만든 순서(id)와 다르게 둬도 order 를 따른다
        $journal = $this->createJournalWithRecords(['squat' => [], 'legPress' => [], 'legCurl' => []]);
        [$squat, $legPress, $legCurl] = $journal->exercises()->orderBy('id')->get();
        $squat->update(['order' => 3]);
        $legCurl->update(['order' => 1]);

        $exercises = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$journal->lesson_id}")->assertStatus(200)->json('data.journal.exercises');

        $this->assertEquals([$legCurl->id, $legPress->id, $squat->id], collect($exercises)->pluck('id')->all());
        $this->assertEquals([1, 2, 3], collect($exercises)->pluck('order')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너_코멘트를_조회할_수_있다()
    {
        $lesson = $this->createEndedLesson();
        $this->writeJournal($lesson, ['review' => '오늘 수고하셨어요.', 'exercises' => $this->exerciseForm($lesson, ['가동범위 많이 좋아졌어요 👍'])])->assertStatus(200);

        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")
            ->assertJsonPath('data.journal.exercises.0.comment', '가동범위 많이 좋아졌어요 👍')
            ->assertJsonPath('data.journal.exercises.1.comment', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동별_세트_기록을_조회할_수_있다()
    {
        // 운동 행마다 기록한 세트가 완료한 순서로 내려간다
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();
        $this->travel(1)->minutes();
        $this->completeSet($lesson, $routineSetIds[1], ['weight' => 70, 'reps' => 10])->assertStatus(200);
        $this->travel(1)->minutes();
        $this->completeSet($lesson, $routineSetIds[0], ['weight' => 60, 'reps' => 12])->assertStatus(200);
        $this->travel(1)->minutes();
        $this->completeSet($lesson, $routineSetIds[4], ['weight' => 60, 'reps' => 12])->assertStatus(200);

        $exercises = $this->getLessonDetail($lesson)->assertStatus(200)->json('data.journal.exercises');

        $this->assertEquals([$routineSetIds[1], $routineSetIds[0]], collect($exercises[0]['sets'])->pluck('routine_set_id')->all());
        $this->assertEquals([$routineSetIds[4]], collect($exercises[1]['sets'])->pluck('routine_set_id')->all());
        $this->assertEquals([], $exercises[2]['sets']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표_세트를_조회할_수_있다()
    {
        // 무게가 가장 큰 세트, 같으면 횟수가 많은 세트다. 기록이 없으면 null
        $journal = $this->createJournalWithRecords(['squat' => [[60, 12], [70, 10], [80, 8], [80, 6]], 'legPress' => [[82.5, 5], [80, 10]], 'legCurl' => []]);

        $exercises = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$journal->lesson_id}")->assertStatus(200)->json('data.journal.exercises');

        $this->assertEquals([['weight' => 80, 'reps' => 8], ['weight' => 82.5, 'reps' => 5], null], collect($exercises)->pluck('best_set')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 루틴에서_운동을_지워도_수업일지_운동은_남는다()
    {
        // 09 루틴 수정으로 구성 운동이 지워지면 일지 운동 행은 남고 routine_exercise_id 만 null 이 된다
        $lesson = $this->createEndedLesson();
        $calfRaise = $this->getJournalExercises($lesson)->last();

        $form = $this->updateFormOf($this->routine);
        array_pop($form['routine_exercises']);
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);

        $this->assertEquals([null, $this->exercises['calfRaise']->id], [$calfRaise->fresh()->routine_exercise_id, $calfRaise->fresh()->exercise_id]);
        $this->assertEquals(6, $this->getJournalExercises($lesson)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_세트_무게를_소수_첫째_자리까지_조회할_수_있다()
    {
        // decimal 이 글자("82.5")가 아니라 숫자로 내려간다. 맨몸은 0 이다
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();
        $this->completeSet($lesson, $routineSetIds[0], ['weight' => 82.5, 'reps' => 8])->assertStatus(200);
        $this->completeSet($lesson, $routineSetIds[1], ['weight' => 0, 'reps' => 12])->assertStatus(200);

        $sets = $this->getLessonDetail($lesson)->json('data.journal.exercises.0.sets');

        $this->assertSame([82.5, 0], collect($sets)->pluck('weight')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_세트_횟수를_조회할_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $this->completeSet($lesson, $this->getRoutineSetIds()[0], ['weight' => 60, 'reps' => 11])->assertStatus(200);

        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.exercises.0.sets.0.reps', 11);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_세트_완료_시각을_조회할_수_있다()
    {
        // 세트를 완료한 시각이다 (created_at)
        $lesson = $this->createStartedLesson();
        $this->travelTo(Carbon::parse('2026-05-12 19:05:00'));
        $this->completeSet($lesson, $this->getRoutineSetIds()[0])->assertStatus(200);

        $completedAt = $this->getLessonDetail($lesson)->json('data.journal.exercises.0.sets.0.created_at');

        $this->assertEquals('2026-05-12 19:05:00', Carbon::parse($completedAt)->timezone(config('app.timezone'))->format('Y-m-d H:i:s'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_완료한_루틴_세트를_조회할_수_있다()
    {
        // 기록한 루틴 세트다. 09 루틴 수정으로 그 세트가 지워지면 기록은 남고 routine_set_id 만 null 이 된다
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();
        $this->completeSet($lesson, $routineSetIds[3], ['weight' => 80, 'reps' => 6])->assertStatus(200);
        $this->getLessonDetail($lesson)->assertJsonPath('data.journal.exercises.0.sets.0.routine_set_id', $routineSetIds[3]);

        $form = $this->updateFormOf($this->routine);
        array_pop($form['routine_exercises'][0]['routine_sets']);
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);

        $this->getLessonDetail($lesson)
            ->assertJsonPath('data.journal.exercises.0.sets.0.routine_set_id', null)
            ->assertJsonPath('data.journal.exercises.0.sets.0.weight', 80);
        $this->assertEquals(1, LessonJournalSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_임시저장_내용을_조회할_수_있다()
    {
        // 불러오기가 이 값으로 총평과 코멘트 칸을 채운다
        $lesson = $this->createStartedLesson();
        $content = ['review' => '오늘 스쿼트 폼이 안정됐어요.', 'exercises' => $this->exerciseForm($lesson, ['3세트까지 기록', null, '세트 구성 메모 저장'])];
        $this->storeDraft($lesson, $content)->assertStatus(200);

        $this->getDrafts($lesson)->assertJsonPath('data.0.content', $content);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_임시저장_시각을_조회할_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $this->travelTo(Carbon::parse('2026-05-12 19:42:00'));
        $this->storeDraft($lesson, ['review' => '오늘 수고하셨어요.'])->assertStatus(200);

        $savedAt = $this->getDrafts($lesson)->json('data.0.created_at');

        $this->assertEquals('2026-05-12 19:42:00', Carbon::parse($savedAt)->timezone(config('app.timezone'))->format('Y-m-d H:i:s'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_임시저장_운동_이름과_요약을_조회할_수_있다()
    {
        // 운동 순서로 처음 코멘트가 있는 운동 행의 이름과 그 코멘트다 (시트 19:21 "레그 프레스 45°", "세트 구성 메모 저장")
        $lesson = $this->createStartedLesson();
        $this->storeDraft($lesson, ['review' => '오늘 총평', 'exercises' => $this->exerciseForm($lesson, [null, '세트 구성 메모 저장'])])->assertStatus(200);

        $this->getDrafts($lesson)->assertJsonPath('data.0.exercise_name', '레그 프레스 45°')->assertJsonPath('data.0.summary', '세트 구성 메모 저장');

        // 코멘트가 하나도 없고 총평만 있으면 운동 이름 없이 총평이다
        $this->storeDraft($lesson, ['review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.', 'exercises' => $this->exerciseForm($lesson, [null, null])])->assertStatus(200);

        $this->getDrafts($lesson)->assertJsonPath('data.0.exercise_name', null)->assertJsonPath('data.0.summary', '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.');
    }
}
