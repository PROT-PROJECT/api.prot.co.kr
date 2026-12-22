<?php

namespace App\Traits;

use App\Enums\NotificationSettingType;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\PushToken;
use Illuminate\Database\Eloquent\Builder;

/*
 * 알림을 받는 계정 (회원 User, 트레이너 Trainer). 알림 목록, 알림설정, 기기 토큰은 계정 morph(account_type, account_id)로 이 계정을 가리킨다.
 * Laravel 알림(Notifiable)은 쓰지 않는다. 보내기는 App\Services\Notifier 가 한다
 */
trait ReceivesNotifications
{
    // 탈퇴(soft delete)한 계정 기기로 푸시가 가지 않게 한다. 탈퇴 함수를 거치지 않는 삭제도 같다. 계정을 복구하면 앱이 열릴 때 토큰을 다시 등록한다
    protected static function bootReceivesNotifications(): void
    {
        static::deleted(function (self $account) {
            $account->pushTokens()->delete();
        });
    }

    /*
     * 그 설정 항목을 끄지 않은 계정 (알림 보내기). 행이 없는 항목은 켜짐이다.
     * 프로모션은 행 대신 마케팅 수신 동의 시각이 있어야 켜짐이다 (정해야할것 15-F4)
     */
    public function scopeWhereNotificationEnabled(Builder $query, string $settingType): void
    {
        if ($settingType === NotificationSettingType::PROMOTION) {
            $query->whereNotNull($query->qualifyColumn('marketing_agreed_at'));

            return;
        }

        $query->whereDoesntHave('notificationSettings', function (Builder $settingQuery) use ($settingType) {
            $settingQuery->where('type', $settingType)->where('is_enabled', 0);
        });
    }

    public function notifications()
    {
        return $this->morphMany(Notification::class, 'account');
    }

    public function notificationSettings()
    {
        return $this->morphMany(NotificationSetting::class, 'account');
    }

    public function pushTokens()
    {
        return $this->morphMany(PushToken::class, 'account');
    }
}
