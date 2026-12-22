<?php

namespace App\Http\Resources;

use App\Models\NotificationSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// 알림설정 항목 하나. 행이 없는 항목도 NotificationSetting::getListOf 가 켜짐으로 채워 넘긴다
/** @mixin NotificationSetting */
class NotificationSettingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type,
            'is_enabled' => $this->is_enabled,
        ];
    }
}
