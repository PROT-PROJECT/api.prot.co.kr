<?php

namespace App\Models;

class ReviewReport extends BaseModel
{
    const ALREADY_REPORTED_MESSAGE = '이미 신고한 리뷰입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function review()
    {
        return $this->belongsTo(Review::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
