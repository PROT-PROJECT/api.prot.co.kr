<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;
use App\Http\Requests\LessonRequest;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\LessonJournal;
use Illuminate\Database\Eloquent\Builder;

class LessonController extends ApiController
{
    public function index(LessonRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $isUpcoming = $request->status === LessonStatus::SCHEDULED;

        $lessons = Lesson::query()
            ->with([
                'trainer',
                'center',
                'journal.exercises' => fn ($exerciseQuery) => $exerciseQuery->ordered(),
                'journal.exercises.exercise',
            ])
            ->where('center_user_id', $centerUser->id)
            ->notCanceled()
            ->when($request->filled('status'), fn (Builder $query) => $query->whereStatusChip($request->status))
            ->when($isUpcoming, fn (Builder $query) => $query->where('scheduled_started_at', '>=', today()->format('Y-m-d H:i:s')))
            ->orderBy('scheduled_started_at', $isUpcoming ? 'asc' : 'desc')
            ->orderBy('id', $isUpcoming ? 'asc' : 'desc')
            ->paginate($request->per_page ?? 10);

        return LessonResource::collection($lessons);
    }

    public function show(Lesson $lesson)
    {
        if (!$lesson->isTakenBy(auth()->user())) {
            return $this->failed(Lesson::NOT_MY_LESSON_MESSAGE);
        }

        $lesson->load(['trainer', ...LessonJournal::getExerciseRelations('journal.')]);

        if ($lesson->journal?->written_at === null) {
            return $this->failed(LessonJournal::NOT_WRITTEN_MESSAGE);
        }

        return $this->success(LessonResource::make($lesson));
    }
}
