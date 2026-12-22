<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/*
 * 게시글 조회 기록 (13). 대표 목록의 글별 조회수(view_count)와 숫자 카드의 이번달 조회수, 전월 대비를 센다.
 * 회원, 트레이너 계정마다 하루 한 번이고 대표, 관리자가 연 것은 세지 않는다 (정해야할것 13-F). 응답에 내려주지 않는다
 */
class NoticeView extends BaseModel
{
    use HasFactory;

    // 본 날(viewed_on)만 남겨 만든 시각, 고친 시각이 없다
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 그 계정의 오늘 조회를 남긴다. 같은 계정이 같은 날 다시 보면 unique (notice_id, account_type, account_id, viewed_on) 에 걸려 넣지 않는다.
     * 동시에 들어와도 한 행이다. 회원과 트레이너는 id 가 겹칠 수 있어 계정 종류(morph 값)까지 남긴다
     */
    public static function record(Notice $notice, Model $account): void
    {
        static::query()->insertOrIgnore([
            'notice_id' => $notice->id,
            'account_type' => $account->getMorphClass(),
            'account_id' => $account->getKey(),
            'viewed_on' => today()->toDateString(),
        ]);
    }

    // 지운 글의 조회도 지난 달 조회수에 남는다
    public function notice()
    {
        return $this->belongsTo(Notice::class)->withTrashed();
    }

    // 본 계정 (회원 User, 트레이너 Trainer)
    public function account()
    {
        return $this->morphTo();
    }
}
