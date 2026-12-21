<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class TrainerBlock extends BaseModel
{
    use HasFactory;

    const ALREADY_BLOCKED_MESSAGE = '이미 차단한 회원입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
