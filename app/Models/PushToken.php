<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/*
 * 앱이 Capacitor 푸시 플러그인으로 받은 FCM 등록 토큰 (기기 하나).
 * 한 기기는 마지막으로 로그인한 계정 하나에만 붙고, 로그아웃과 탈퇴 때 지운다 (정해야할것 15-F8)
 */
class PushToken extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 등록. 다른 계정이 쓰던 토큰이면 이 계정으로 옮긴다 (token unique 와 upsert 라 동시에 보내도 행은 하나다).
     * 한 기기에서 회원앱과 트레이너앱을 쓰면 토큰이 달라 각 앱 토큰이 각 계정에 붙는다
     */
    public static function register(Model $account, string $token): void
    {
        static::query()->upsert(
            [['token' => $token, 'account_type' => $account->getMorphClass(), 'account_id' => $account->getKey()]],
            ['token'],
            ['account_type', 'account_id', 'updated_at'],
        );
    }

    // 지우기 (로그아웃 직전). 그 계정의 토큰만 지우고, 없으면 지울 것이 없다
    public static function unregister(Model $account, string $token): void
    {
        static::query()->whereMorphedTo('account', $account)->where('token', $token)->delete();
    }

    // 이 기기로 로그인한 계정 (회원 User, 트레이너 Trainer)
    public function account()
    {
        return $this->morphTo();
    }
}
