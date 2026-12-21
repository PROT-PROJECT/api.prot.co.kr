<?php

namespace App\Http\Resources;

use App\Models\Lesson;
use Illuminate\Http\Request;

class LessonRecordResource extends LessonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'record_status' => $this->getRecordStatus(),
        ];
    }
}
