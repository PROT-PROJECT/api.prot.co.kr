<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 트레이너가 회원을 차단한 행 (트레이너앱 대화 머리줄의 차단, 사용자 지시 12-02 Apple 1.2 심사 대응). 켜고 끄는 사용자별 상태라 해제하면 행을 지운다.
 * 회원이 한 차단(Block)과 같이 차단한 동안 그 회원과의 대화에는 두 쪽 모두 보낼 수 없다 (정해야할것 12-D)
 */
class TrainerBlock extends BaseModel
{
    use HasFactory;

    const ALREADY_BLOCKED_MESSAGE = '이미 차단한 회원입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 차단한 트레이너
    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    // 차단된 회원 계정. 탈퇴한 회원의 차단도 남는다
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
