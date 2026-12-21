<?php

namespace App\Models;

use App\Enums\ConsentDocument;
use App\Enums\NotificationSettingType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NotificationSetting extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getListOf(User|Trainer $account): Collection
    {
        $types = $account instanceof Trainer ? NotificationSettingType::forTrainer() : NotificationSettingType::forUser();
        $settings = $account->notificationSettings()->get()->keyBy('type');

        return collect($types)->map(function (string $type) use ($account, $settings) {
            if ($type === NotificationSettingType::PROMOTION) {
                return new static(['type' => $type, 'is_enabled' => $account->marketing_agreed_at === null ? 0 : 1]);
            }

            return $settings->get($type) ?? new static(['type' => $type, 'is_enabled' => 1]);
        });
    }

    public static function change(User|Trainer $account, string $type, bool $isEnabled): Collection
    {
        if ($type === NotificationSettingType::PROMOTION) {
            $account = DB::transaction(function () use ($account, $isEnabled) {
                $lockedAccount = $account::query()->lockForUpdate()->findOrFail($account->id);
                $isAgreed = $lockedAccount->marketing_agreed_at !== null;

                if ($isEnabled && !$isAgreed) {
                    $lockedAccount->update(['marketing_agreed_at' => now()->format('Y-m-d H:i:s')]);
                    $lockedAccount->recordConsent(ConsentDocument::MARKETING);
                }
                if (!$isEnabled && $isAgreed) {
                    $lockedAccount->update(['marketing_agreed_at' => null]);
                    $lockedAccount->withdrawConsent(ConsentDocument::MARKETING);
                }

                return $lockedAccount;
            });
        } else {
            static::query()->upsert(
                [['account_type' => $account->getMorphClass(), 'account_id' => $account->id, 'type' => $type, 'is_enabled' => $isEnabled ? 1 : 0]],
                ['account_type', 'account_id', 'type'],
                ['is_enabled', 'updated_at'],
            );
        }

        return static::getListOf($account);
    }

    public function account()
    {
        return $this->morphTo();
    }
}
