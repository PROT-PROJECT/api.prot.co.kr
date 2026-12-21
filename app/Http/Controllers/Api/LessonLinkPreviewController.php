<?php

namespace App\Http\Controllers\Api;

use App\Models\Lesson;
use App\Services\LinkPreview;

class LessonLinkPreviewController extends ApiController
{
    public function show(Lesson $lesson, LinkPreview $linkPreview)
    {
        if (!$lesson->isTakenBy(auth()->user())) {
            return $this->failed(Lesson::NOT_MY_LESSON_MESSAGE);
        }

        return $this->respondJournalLinkPreview($lesson, $linkPreview);
    }
}
