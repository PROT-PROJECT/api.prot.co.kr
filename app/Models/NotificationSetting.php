<?php

namespace App\Models;

use App\Enums\ConsentDocument;
use App\Enums\NotificationSettingType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
 * 알림설정 항목 하나. 행이 없는 항목은 켜짐이다 (Figma 처음 값이 프로모션만 꺼짐이고 나머지는 켜짐).
 * 프로모션은 가입의 마케팅 정보 수신 동의와 같은 동의라 행을 두지 않고 계정의 marketing_agreed_at 으로 정한다 (정해야할것 15-F4)
 */
class NotificationSetting extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 그 계정(회원, 트레이너)의 항목을 화면 순서대로. 행이 없는 항목은 켜짐으로 채운 저장하지 않은 행이다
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

    /*
     * 항목 하나 켜고 끄기 (회원, 트레이너 알림설정이 같이 쓴다). 바뀐 항목 목록을 돌려준다.
     * 프로모션은 마케팅 수신 동의 시각을 바꾼다 (켜면 지금, 이미 있으면 그대로, 끄면 null).
     * 처음 바꾸는 요청이 겹쳐도 unique (account_type, account_id, type) 와 upsert 라 행은 하나다
     */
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

    // 설정한 계정 (회원 User, 트레이너 Trainer)
    public function account()
    {
        return $this->morphTo();
    }
}
