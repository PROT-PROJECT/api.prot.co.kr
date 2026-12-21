<?php

namespace App\Traits;

use App\Enums\NotificationSettingType;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\PushToken;
use Illuminate\Database\Eloquent\Builder;

trait ReceivesNotifications
{
    protected static function bootReceivesNotifications(): void
    {
        static::deleted(function (self $account) {
            $account->pushTokens()->delete();
        });
    }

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
