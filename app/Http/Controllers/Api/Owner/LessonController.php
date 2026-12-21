<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Services\LinkPreview;
use Illuminate\Http\Exceptions\HttpResponseException;

class LessonController extends ApiController
{
    const NOT_MY_CENTER_LESSON_MESSAGE = '자기 센터 수업만 볼 수 있습니다.';

    public function show(Lesson $lesson)
    {
        $this->checkCenterLessonOrFail($lesson);

        $lesson->load(['trainer', 'centerUser', ...LessonJournal::getExerciseRelations('journal.')]);

        return $this->success(LessonResource::make($lesson));
    }

    public function linkPreview(Lesson $lesson, LinkPreview $linkPreview)
    {
        $this->checkCenterLessonOrFail($lesson);

        return $this->respondJournalLinkPreview($lesson, $linkPreview);
    }

    private function checkCenterLessonOrFail(Lesson $lesson): void
    {
        if ($lesson->center_id !== $this->getCurrentCenterOrFail()->id) {
            throw new HttpResponseException($this->failed(self::NOT_MY_CENTER_LESSON_MESSAGE));
        }
    }
}
