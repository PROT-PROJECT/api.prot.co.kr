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

/*
 * 08 수업과 수업일지 테스트(LessonsTest, LessonJournalsTest)가 같이 쓰는 센터, 사람, 운동, 루틴, 수업 만들기.
 * 2026년 5월 12일(화) 18:50 을 지금으로 둔다 (오늘 19:00 수업 10분 전, 수업시작확정 모달 "10분 전").
 * 김민수는 강남점과 짐무드 선릉점에 활동중이고 지금 센터는 강남점이다. 로그인한 회원(user)은 강남점 이지훈이고 박지영(other)과 함께 김민수 담당이다
 */
trait CreatesLessons
{
    use CreatesRoutines, CreatesTrainers;

    protected Center $gangnam;

    protected Center $seolleung;

    protected Trainer $kimMinsu;

    protected Trainer $parkJungho;

    // 로그인한 회원 이지훈의 강남점 명부 행
    protected CenterUser $leeJihoon;

    // 같은 센터 다른 회원 ($this->other)
    protected CenterUser $parkJiyoung;

    // 운동 키 => Exercise (squat, legPress, legCurl, lunge, extension, calfRaise, romanian)
    protected array $exercises = [];

    // 김민수가 이지훈에게 쓴 하체 집중 루틴 (운동 6개, 세트 설정 화면 4세트씩)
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

    // 김민수가 그 회원에게 쓴 하체 집중 루틴 (운동 6개 x 세트 설정 화면 4세트)
    protected function createFocusedRoutine(CenterUser $centerUser, array $attributes = [], ?Trainer $trainer = null): Routine
    {
        $routineExercises = collect(['squat', 'legPress', 'legCurl', 'lunge', 'extension', 'calfRaise'])
            ->map(fn (string $exerciseKey) => [$this->exercises[$exerciseKey], null])
            ->all();

        return $this->createRoutineWithSets($trainer ?? $this->kimMinsu, $centerUser, ['title' => '하체 집중 루틴', 'body_part' => BodyPart::LOWER, ...$attributes], $routineExercises);
    }

    /*
     * 그 회원(기본 이지훈)의 그 트레이너(기본 김민수) 이용권으로 만든 수업. 기본은 오늘 19:00 ~ 20:00 예정 11회차다.
     * 예정 시각만 바꾸려면 scheduled_started_at 을 주면 끝나는 시각은 1시간 뒤다
     */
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

    // 수업 시작 (수업 루틴 선택의 수업 시작). 기본은 김민수가 하체 집중 루틴으로 시작한다
    protected function startLesson(Lesson $lesson, ?Routine $routine = null, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/start", ['routine_id' => ($routine ?? $this->routine)->id]);
    }

    // 하체 집중 루틴으로 시작한 진행 중 수업 (API 로 시작한다)
    protected function createStartedLesson(array $attributes = [], ?CenterUser $centerUser = null): Lesson
    {
        $lesson = $this->createLesson($attributes, $centerUser);
        $routine = $centerUser === null ? $this->routine : $this->createFocusedRoutine($centerUser);

        $this->startLesson($lesson, $routine)->assertStatus(200);

        return $lesson->refresh();
    }

    // 세트 완료 (기본은 루틴 목표값 그대로)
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

    // 시작해 58분 뒤에 끝낸 수업 (19:00 시작, 19:58 종료). 지금은 종료 시각이다
    protected function createEndedLesson(array $attributes = [], ?CenterUser $centerUser = null): Lesson
    {
        $this->travelTo(today()->setTime(19, 0));
        $lesson = $this->createStartedLesson($attributes, $centerUser);

        $this->travel(58)->minutes();
        $this->endLesson($lesson)->assertStatus(200);

        return $lesson->refresh();
    }

    // 루틴 운동 order, 세트 order 순으로 놓은 루틴 세트 id
    protected function getRoutineSetIds(?Routine $routine = null)
    {
        return ($routine ?? $this->routine)->fresh()->getOrderedRoutineSets()->pluck('id');
    }
}
