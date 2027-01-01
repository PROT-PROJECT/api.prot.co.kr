<?php

namespace App\Models;

/*
 * 리뷰를 신고한 행. 회원은 다른 회원의 리뷰를(회원앱 리뷰 카드 점 세 개 메뉴), 트레이너는 받은 리뷰를(트레이너앱 리뷰 카드 점 세 개 메뉴, 사용자 지시 12-02) 신고한다.
 * 관리자가 처리를 마치면 handled_at 을 채우고, 처리 전에는 같은 사람이 다시 신고하지 못한다. 신고한 사람은 회원(user_id)과 트레이너(trainer_id) 중 하나만 채운다. 관리자 리뷰 목록이 둘을 같이 센 신고 수로 거른다
 */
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

    // 신고한 회원. 탈퇴한 회원의 신고도 남는다. 트레이너가 신고한 행은 비어 있다
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    // 신고한 트레이너. 탈퇴한 트레이너의 신고도 남는다. 회원이 신고한 행은 비어 있다
    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
