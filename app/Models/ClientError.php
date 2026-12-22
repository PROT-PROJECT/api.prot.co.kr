<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

// 프론트가 보낸 화면 오류 기록. 접속 IP 와 화면 주소가 들어있어 기간이 지나면 지운다
class ClientError extends BaseModel
{
    use MassPrunable;

    // 보관하는 달 수. 앱 개인정보처리방침에 적은 기간이라 바꾸면 그 글도 같이 바꾼다
    const KEEP_MONTHS = 3;

    // model:prune 이 매일 지운다 (Kernel 스케줄)
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }

    // 오류를 보낸 계정 (회원 User, 트레이너 Trainer, 관리자 Admin). 로그인하지 않았으면 null
    public function account()
    {
        return $this->morphTo();
    }
}
