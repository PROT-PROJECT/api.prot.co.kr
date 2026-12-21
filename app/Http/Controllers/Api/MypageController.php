<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;

class MypageController extends ApiController
{
    public function show()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        return $this->success([
            'check_in_count' => $centerUser->checkIns()->count(),
            'completed_lesson_count' => $centerUser->lessons()->where('status', LessonStatus::COMPLETED)->count(),
        ]);
    }
}
