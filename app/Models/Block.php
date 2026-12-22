<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

// 회원이 트레이너를 차단한 행 (12 채팅 설정). 켜고 끄는 사용자별 상태라 해제하면 행을 지운다
class Block extends BaseModel
{
    use HasFactory;

    const ALREADY_BLOCKED_MESSAGE = '이미 차단한 트레이너입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 차단한 회원
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    // 차단된 트레이너. 탈퇴한 트레이너도 이름이 보인다
    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
