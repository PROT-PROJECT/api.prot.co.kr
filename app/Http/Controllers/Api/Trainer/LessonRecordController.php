<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LessonRecordRequest;
use App\Http\Resources\LessonRecordResource;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LessonRecordController extends ApiController
{
    public function index(LessonRecordRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $lessons = Lesson::query()
            ->with(['centerUser', 'journal' => fn ($journalQuery) => $journalQuery->withCount('drafts')])
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->needingRecord()
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 20);

        return LessonRecordResource::collection($lessons);
    }

    public function confirm(LessonRecordRequest $request, Lesson $lesson)
    {
        $this->checkTrainerLessonOrFail($lesson);

        $result = DB::transaction(function () use ($request, $lesson) {
            $lesson = Lesson::query()->with('journal')->lockForUpdate()->findOrFail($lesson->id);

            if (!$lesson->canConfirmRecord()) {
                return Lesson::NOT_CONFIRMABLE_MESSAGE;
            }

            $lessonDate = Carbon::parse($lesson->scheduled_started_at)->format('Y-m-d');
            $endedAt = Carbon::parse("{$lessonDate} {$request->ended_at}");

            if ($endedAt->gt(now())) {
                return '아직 지나지 않은 시간은 넣을 수 없습니다.';
            }

            $lesson->update([
                'status' => LessonStatus::COMPLETED,
                'started_at' => "{$lessonDate} {$request->started_at}:00",
                'ended_at' => $endedAt->format('Y-m-d H:i:s'),
                'confirmed_at' => $lesson->confirmed_at ?? now()->format('Y-m-d H:i:s'),
                ...$lesson->getClearedPauseAttributes(),
            ]);

            if ($lesson->journal === null) {
                $lesson->journal()->create();
            }

            return $lesson;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(LessonResource::make($result->refresh()->loadTrainerDetail()));
    }
}
