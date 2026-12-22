<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\NotificationSettingRequest;
use App\Http\Resources\NotificationSettingResource;
use App\Models\NotificationSetting;

// 회원 알림설정 6항목 (NotificationSettingType::forUser)
class NotificationSettingController extends ApiController
{
    public function index()
    {
        return NotificationSettingResource::collection(NotificationSetting::getListOf(auth()->user()));
    }

    /** 항목 하나 켜고 끄기. 프로모션은 마케팅 수신 동의 시각을 바꾼다. 바뀐 6항목을 돌려준다
     */
    public function update(NotificationSettingRequest $request)
    {
        $settings = NotificationSetting::change(auth()->user(), $request->type, $request->boolean('is_enabled'));

        return $this->success(NotificationSettingResource::collection($settings));
    }
}
