<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class Block extends BaseModel
{
    use HasFactory;

    const ALREADY_BLOCKED_MESSAGE = '이미 차단한 트레이너입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
