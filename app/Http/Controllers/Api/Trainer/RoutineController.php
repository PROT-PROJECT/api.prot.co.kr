<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\Workout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 회원 루틴 목록과 회원 일지 작성 (운동추가, 세트 설정에서 고른 값을 저장하기, 임시저장이 한 번에 보낸다).
 * 담당 회원 루틴 가운데 자기가 쓴 것만 다룬다 (정해야할것 09-F). 지우는 API 는 없다 (09-H)
 */
class RoutineController extends ApiController
{
    // 담당이 끝난 회원의 일지는 보기만 한다
    const ENDED_ASSIGNMENT_MESSAGE = '담당이 끝난 회원의 일지는 저장할 수 없습니다.';

    /** 담당 회원에게 내가 쓴 루틴. 임시저장도 나온다. 수업 루틴 선택(08)은 is_draft=0 으로 저장한 일지만 고른다
     */
    public function index(RoutineRequest $request)
    {
        $centerUser = $this->getManagedCenterUserOrFail((int) $request->center_user_id);

        $routines = Routine::query()
            ->where('center_user_id', $centerUser->id)
            ->where('trainer_id', auth()->id())
            ->when($request->filled('is_draft'), function ($query) use ($request) {
                $query->where('is_draft', $request->boolean('is_draft') ? 1 : 0);
            })
            ->withCardValues()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return RoutineResource::collection($routines);
    }

    /** 회원 일지 수정 화면 채우기 (운동, 세트까지)
     */
    public function show(Routine $routine)
    {
        if ($routine->trainer_id !== auth()->id()) {
            return $this->failed('본인이 작성한 일지만 볼 수 있습니다.');
        }

        $this->getManagedCenterUserOrFail($routine->center_user_id);

        return $this->success(RoutineResource::make($routine->loadDetail()));
    }

    /** 새 일지 저장하기(is_draft 0)와 처음 임시저장(is_draft 1). 운동과 세트는 배열 순서대로 순서를 1 부터 매긴다
     */
    public function store(RoutineRequest $request)
    {
        $centerUser = $this->getManagedCenterUserOrFail((int) $request->center_user_id);

        if (TrainerUser::isHandedOver(auth()->id(), $centerUser->id)) {
            return $this->failed(self::ENDED_ASSIGNMENT_MESSAGE);
        }

        $routineExercises = $this->getRequestedRoutineExercises($request);

        if (!Exercise::existsAll($routineExercises->pluck('exercise_id'))) {
            return $this->failed(Exercise::MISSING_MESSAGE);
        }

        $routine = DB::transaction(function () use ($request, $centerUser, $routineExercises) {
            /*
             * 잠그는 순서는 트레이너, 명부 행, 센터다 (00 공통 규칙). 루틴을 넣을 때 외래 키 검사가 센터, 명부, 트레이너 행에 공유 잠금을 걸어서
             * 먼저 잡지 않으면 같은 회원의 상담 신청(명부 행, 센터), 예약 수락(트레이너, 명부 행)과 반대 순서가 된다. 트레이너는 공유 잠금이다
             */
            Trainer::query()->whereKey(auth()->id())->sharedLock()->first();
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $routine = Routine::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'trainer_id' => auth()->id(),
                ...$this->getRoutineValues($request),
            ]);

            $this->syncRoutineExercises($routine, $routineExercises);

            return $routine;
        });

        // 컬럼 기본값과 글자로 온 숫자가 응답에 그대로 나가지 않게 저장한 값을 다시 읽는다
        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    /** 일지 고치기. 보낸 id 의 운동, 세트는 고치고, id 가 없으면 만들고, 보내지 않은 기존 운동, 세트는 지운다.
     * 세트를 지워도 회원이 남긴 기록(WorkoutSet)은 routine_set_id 만 비고 남는다. 임시저장한 일지를 저장하기로 보내면 저장한 일지가 된다.
     * 기록이 없던 세트를 빼서 남은 세트가 없어진 이 루틴의 진행 중 운동은 끝낸다 (끝나지 않으면 그날 그 루틴을 다시 시작할 수 없다)
     */
    public function update(RoutineRequest $request, Routine $routine)
    {
        if ($routine->trainer_id !== auth()->id()) {
            return $this->failed('본인이 작성한 일지만 수정할 수 있습니다.');
        }

        $this->getManagedCenterUserOrFail($routine->center_user_id);

        if (TrainerUser::isHandedOver(auth()->id(), $routine->center_user_id)) {
            return $this->failed(self::ENDED_ASSIGNMENT_MESSAGE);
        }

        $routineExercises = $this->getRequestedRoutineExercises($request);

        $rejectedMessage = DB::transaction(function () use ($request, $routine, $routineExercises) {
            // 같은 일지를 두 기기에서 동시에 저장해도 운동, 세트가 섞이지 않게 루틴 행을 잡고 확인한 뒤 고친다
            $routine = Routine::query()->lockForUpdate()->findOrFail($routine->id);

            if (!$routine->is_draft && $request->boolean('is_draft')) {
                return '이미 저장한 일지는 임시저장할 수 없습니다.';
            }

            $savedRoutineExercises = $routine->routineExercises()->with('routineSets')->get()->keyBy('id');
            $rejectedMessage = $this->getRejectedIdMessage($routineExercises, $savedRoutineExercises);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            // 관리자가 지운 운동이 든 행은 운동을 바꾸지 않으면 그대로 저장한다 (운동추가 목록에서만 빠진다)
            $changedExerciseIds = $routineExercises
                ->reject(fn (array $values) => isset($values['id']) && $savedRoutineExercises[(int) $values['id']]->exercise_id === (int) $values['exercise_id'])
                ->pluck('exercise_id');

            if (!Exercise::existsAll($changedExerciseIds)) {
                return Exercise::MISSING_MESSAGE;
            }

            /*
             * 세트를 지우기 전에 진행 중 운동을 잡는다. 세트 완료는 운동 행을 잡은 뒤 세트를 가리키는 기록을 남기므로
             * 세트를 먼저 지우고 운동을 잡으면 서로를 기다릴 수 있다 (MySQL 교착)
             */
            $inProgressWorkouts = Workout::query()
                ->where('routine_id', $routine->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->get();

            /*
             * 이 루틴으로 진행 중인 수업도 세트를 지우기 전에 잡는다. 08 세트 완료는 수업 행을 잡은 뒤 세트를 가리키는 기록을 남기므로,
             * 잡지 않으면 지우는 세트를 가리키는 기록을 남기려다 외래 키 오류가 난다.
             * 수업은 트레이너가 수업 종료로 끝내므로 남은 세트가 없어져도 끝내지 않는다 (지금 세트가 null 이 된다)
             */
            $inProgressLessonIds = LessonJournal::query()
                ->where('routine_id', $routine->id)
                ->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->where('status', LessonStatus::IN_PROGRESS))
                ->pluck('lesson_id');
            Lesson::query()->whereKey($inProgressLessonIds)->lockForUpdate()->get();

            $routine->update($this->getRoutineValues($request));
            $this->syncRoutineExercises($routine, $routineExercises);

            $inProgressWorkouts->each(fn (Workout $workout) => $workout->endIfNoRemainingSet());

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    private function getRoutineValues(RoutineRequest $request): array
    {
        return [
            'title' => $request->title,
            'body_part' => $request->body_part,
            'difficulty' => $request->difficulty,
            'target_minutes' => $request->target_minutes,
            'memo' => $request->memo,
            // 빈 목록은 비운 값으로 둔다 (폼 전송은 빈 목록 대신 빈 값을 보낸다)
            'repeat_weekdays' => empty($request->repeat_weekdays) ? null : array_values($request->repeat_weekdays),
            'is_start_alarm_on' => $request->boolean('is_start_alarm_on') ? 1 : 0,
            'start_alarm_time' => $request->start_alarm_time,
            'is_draft' => $request->boolean('is_draft') ? 1 : 0,
        ];
    }

    // 배열 순서가 화면 순서다 (끌어서 옮긴 순서). 규칙에 있는 값만 쓴다 (새 일지 저장은 운동, 세트 id 를 받지 않는다)
    private function getRequestedRoutineExercises(RoutineRequest $request): Collection
    {
        return collect($request->validated()['routine_exercises'] ?? [])->values();
    }

    // 보낸 운동 id 는 이 일지의 운동이어야 하고, 세트 id 는 그 운동의 세트여야 한다. 새 운동(id 없음)에는 기존 세트 id 를 붙일 수 없다
    private function getRejectedIdMessage(Collection $routineExercises, Collection $savedRoutineExercises): ?string
    {
        foreach ($routineExercises as $values) {
            $savedRoutineExercise = isset($values['id']) ? $savedRoutineExercises->get((int) $values['id']) : null;

            if (isset($values['id']) && $savedRoutineExercise === null) {
                return '이 일지의 운동이 아닙니다.';
            }

            $savedRoutineSetIds = $savedRoutineExercise?->routineSets->pluck('id') ?? collect();

            foreach ($values['routine_sets'] as $setValues) {
                if (isset($setValues['id']) && !$savedRoutineSetIds->contains((int) $setValues['id'])) {
                    return '이 일지의 세트가 아닙니다.';
                }
            }
        }

        return null;
    }

    /*
     * 보낸 대로 운동, 세트를 맞춘다. 보내지 않은 운동은 지우고(세트는 cascadeOnDelete 로 같이 지워진다), 순서는 배열 순서대로 1 부터 다시 매긴다.
     * 지운 세트를 가리키던 회원 기록은 routine_set_id 만 비고 남는다 (workout_sets nullOnDelete)
     */
    private function syncRoutineExercises(Routine $routine, Collection $routineExercises): void
    {
        $routine->routineExercises()->whereNotIn('id', $routineExercises->pluck('id')->filter()->map(fn ($id) => (int) $id))->delete();

        foreach ($routineExercises as $index => $values) {
            $attributes = [
                'exercise_id' => $values['exercise_id'],
                'order' => $index + 1,
                'rest_seconds' => $values['rest_seconds'] ?? null,
                'tempo' => $values['tempo'] ?? null,
                'target_rpe' => $values['target_rpe'] ?? null,
                'comment' => $values['comment'] ?? null,
            ];

            $routineExercise = isset($values['id'])
                ? tap($routine->routineExercises()->findOrFail($values['id']))->update($attributes)
                : $routine->routineExercises()->create($attributes);

            $this->syncRoutineSets($routineExercise, collect($values['routine_sets'])->values());
        }
    }

    private function syncRoutineSets(RoutineExercise $routineExercise, Collection $routineSets): void
    {
        $routineExercise->routineSets()->whereNotIn('id', $routineSets->pluck('id')->filter()->map(fn ($id) => (int) $id))->delete();

        foreach ($routineSets as $index => $values) {
            $attributes = [
                'order' => $index + 1,
                'type' => $values['type'],
                'weight' => $values['weight'],
                'reps' => $values['reps'],
            ];

            isset($values['id'])
                ? $routineExercise->routineSets()->findOrFail($values['id'])->update($attributes)
                : $routineExercise->routineSets()->create($attributes);
        }
    }
}
