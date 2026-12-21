<?php

namespace App\Models;

class LessonKeyword extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }
}
