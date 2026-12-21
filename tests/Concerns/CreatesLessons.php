<?php

namespace Tests\Concerns;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\Routine;
use App\Models\Trainer;
use App\Models\TrainerUser;
use Carbon\Carbon;

trait CreatesLessons
{
    use CreatesRoutines, CreatesTrainers;

    protected Center $gangnam;

    protected Center $seolleung;

    protected Trainer $kimMinsu;

    protected Trainer $parkJungho;

    protected CenterUser $leeJihoon;

    protected CenterUser $parkJiyoung;

    protected array $exercises = [];

    protected Routine $routine;

    protected function setUpLessonPeople(): void
    {
        $this->travelTo(Carbon::parse('2026-05-12 18:50:00'));

        $owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점', 'owner_id' => $owner->id]);
        $owner->update(['center_id' => $this->gangnam->id]);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->other->update(['name' => '박지영', 'center_id' => $this->gangnam->id]);
        $this->parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);

        foreach ([$this->leeJihoon, $this->parkJiyoung] as $centerUser) {
            TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);
        }

        $exercises = [
            'squat' => '바벨 백 스쿼트',
            'legPress' => '레그 프레스 45°',
            'legCurl' => '레그 컬',
            'lunge' => '덤벨 런지',
            'extension' => '레그 익스텐션',
            'calfRaise' => '카프 레이즈',
            'romanian' => '루마니안 데드리프트',
        ];

        foreach ($exercises as $key => $name) {
            $this->exercises[$key] = Exercise::factory()->create(['name' => $name, 'part' => BodyPart::LOWER]);
        }

        $this->routine = $this->createFocusedRoutine($this->leeJihoon);
    }

    protected function createFocusedRoutine(CenterUser $centerUser, array $attributes = [], ?Trainer $trainer = null): Routine
    {
        $routineExercises = collect(['squat', 'legPress', 'legCurl', 'lunge', 'extension', 'calfRaise'])
            ->map(fn (string $exerciseKey) => [$this->exercises[$exerciseKey], null])
            ->all();

        return $this->createRoutineWithSets($trainer ?? $this->kimMinsu, $centerUser, ['title' => '하체 집중 루틴', 'body_part' => BodyPart::LOWER, ...$attributes], $routineExercises);
    }

    protected function createLesson(array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        $ptTicket = PtTicket::factory()->for($centerUser ?? $this->leeJihoon)->create([
            'trainer_id' => ($trainer ?? $this->kimMinsu)->id,
            'name' => '여름맞이 특가 PT 30회권',
            'lesson_count' => 30,
        ]);
        $scheduledStartedAt = Carbon::parse($attributes['scheduled_started_at'] ?? today()->setTime(19, 0));

        return Lesson::factory()->for($ptTicket)->create([
            'round' => 11,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            ...$attributes,
        ]);
    }

    protected function startLesson(Lesson $lesson, ?Routine $routine = null, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/start", ['routine_id' => ($routine ?? $this->routine)->id]);
    }

    protected function createStartedLesson(array $attributes = [], ?CenterUser $centerUser = null): Lesson
    {
        $lesson = $this->createLesson($attributes, $centerUser);
        $routine = $centerUser === null ? $this->routine : $this->createFocusedRoutine($centerUser);

        $this->startLesson($lesson, $routine)->assertStatus(200);

        return $lesson->refresh();
    }

    protected function completeSet(Lesson $lesson, int $routineSetId, array $overrides = [], ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/sets", [
            'routine_set_id' => $routineSetId,
            'weight' => 80,
            'reps' => 8,
            ...$overrides,
        ]);
    }

    protected function endLesson(Lesson $lesson, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/end");
    }

    protected function createEndedLesson(array $attributes = [], ?CenterUser $centerUser = null): Lesson
    {
        $this->travelTo(today()->setTime(19, 0));
        $lesson = $this->createStartedLesson($attributes, $centerUser);

        $this->travel(58)->minutes();
        $this->endLesson($lesson)->assertStatus(200);

        return $lesson->refresh();
    }

    protected function getRoutineSetIds(?Routine $routine = null)
    {
        return ($routine ?? $this->routine)->fresh()->getOrderedRoutineSets()->pluck('id');
    }
}
