<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Center;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class LessonController extends ApiController
{
    public function index(LessonRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUser = $request->filled('center_user_id') ? $this->getManagedCenterUserOrFail((int) $request->center_user_id) : null;
        $direction = $request->filled('date') ? 'asc' : 'desc';

        $dayQuery = fn () => Lesson::query()
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->notCanceled()
            ->when($centerUser, fn (Builder $query) => $query->where('center_user_id', $centerUser->id))
            ->when($request->filled('date'), fn (Builder $query) => $query->scheduledOn($request->date));

        $lessons = $dayQuery()
            ->with(['centerUser', 'journal.sets'])
            ->when($request->filled('status'), fn (Builder $query) => $query->whereStatusChip($request->status))
            ->orderBy('scheduled_started_at', $direction)
            ->orderBy('id', $direction)
            ->paginate($request->per_page ?? 10);

        $resource = LessonResource::collection($lessons);

        if ($request->filled('date')) {
            $statuses = $dayQuery()->pluck('status');

            $resource->additional(['counts' => [
                'total' => $statuses->count(),
                'completed' => $statuses->filter(fn (string $status) => $status === LessonStatus::COMPLETED)->count(),
                'scheduled' => $statuses->filter(fn (string $status) => in_array($status, Lesson::UNFINISHED_STATUSES, true))->count(),
            ]]);
        }

        return $resource;
    }

    public function show(Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        return $this->success(LessonResource::make($lesson->loadTrainerDetail()));
    }

    public function start(LessonRequest $request, Lesson $lesson)
    {
        $result = DB::transaction(function () use ($request, $lesson) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $center = $trainer->getCurrentCenter();

            if (!$center) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            $routine = Routine::query()->lockForUpdate()->find($request->routine_id);

            $lesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lesson->trainer_id !== $trainer->id || $lesson->center_id !== $center->id) {
                return Lesson::NOT_MY_LESSON_MESSAGE;
            }

            if ($lesson->status !== LessonStatus::SCHEDULED) {
                return '예정된 수업만 시작할 수 있습니다.';
            }

            if ($lesson->isStartMissed()) {
                return Lesson::START_MISSED_MESSAGE;
            }

            if (!Carbon::parse($lesson->scheduled_started_at)->isToday()) {
                return '오늘 수업만 시작할 수 있습니다.';
            }

            if (!$routine || $routine->center_user_id !== $lesson->center_user_id || $routine->trainer_id !== $trainer->id) {
                return '이 회원의 루틴이 아닙니다.';
            }

            if ($routine->is_draft) {
                return '저장한 루틴으로만 시작할 수 있습니다.';
            }

            $routineExercises = $routine->routineExercises()->ordered()->sharedLock()->get();

            if ($routineExercises->isEmpty()) {
                return '운동이 없는 루틴으로는 시작할 수 없습니다.';
            }

            $inProgressLesson = Lesson::findInProgressOf($trainer->id);

            if ($inProgressLesson !== null) {
                return $inProgressLesson->getInProgressExistsMessageFor($lesson);
            }

            if ($lesson->journal()->exists()) {
                return '이미 수업일지가 있는 수업입니다.';
            }

            $lesson->update([
                'status' => LessonStatus::IN_PROGRESS,
                'started_at' => now()->format('Y-m-d H:i:s'),
                ...$lesson->getClearedPauseAttributes(),
            ]);

            $journal = $lesson->journal()->create([
                'routine_id' => $routine->id,
                'body_part' => $routine->body_part,
            ]);

            $routineExercises->values()->each(fn (RoutineExercise $routineExercise, int $index) => $journal->exercises()->create([
                'routine_exercise_id' => $routineExercise->id,
                'exercise_id' => $routineExercise->exercise_id,
                'order' => $index + 1,
            ]));

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->loadTrainerDetail()));
    }

    public function memo(LessonRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $updatedCount = Lesson::query()
            ->whereKey($lesson->id)
            ->where('status', LessonStatus::IN_PROGRESS)
            ->update(['memo' => $request->memo]);

        if ($updatedCount === 0) {
            return $this->failed(Lesson::NOT_IN_PROGRESS_MESSAGE);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }

    public function pause(Lesson $lesson)
    {
        return $this->updateInProgressLesson($lesson, function (Lesson $lockedLesson) {
            if ($lockedLesson->paused_at !== null) {
                return '이미 멈춘 수업입니다.';
            }

            $lockedLesson->pause();

            return null;
        });
    }

    public function resume(Lesson $lesson)
    {
        return $this->updateInProgressLesson($lesson, function (Lesson $lockedLesson) {
            if ($lockedLesson->paused_at === null) {
                return '멈추지 않은 수업입니다.';
            }

            $lockedLesson->resume();

            return null;
        });
    }

    public function end(Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $result = DB::transaction(function () use ($lesson) {
            $lesson = Lesson::lockForLessonNotice($lesson);

            if ($lesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

            $lesson->resume();
            $lesson->update([
                'status' => LessonStatus::COMPLETED,
                'ended_at' => now()->format('Y-m-d H:i:s'),
            ]);

            Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->loadTrainerDetail()));
    }

    private function updateInProgressLesson(Lesson $lesson, callable $update)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $rejectedMessage = DB::transaction(function () use ($lesson, $update) {
            $lockedLesson = Lesson::query()->lockForUpdate()->findOrFail($lesson->id);

            if ($lockedLesson->status !== LessonStatus::IN_PROGRESS) {
                return Lesson::NOT_IN_PROGRESS_MESSAGE;
            }

            return $update($lockedLesson);
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(LessonResource::make($lesson->refresh()->loadTrainerDetail()));
    }
}
