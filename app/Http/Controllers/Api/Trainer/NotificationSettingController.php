<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\NotificationSettingRequest;
use App\Http\Resources\NotificationSettingResource;
use App\Models\NotificationSetting;

class NotificationSettingController extends ApiController
{
    public function index()
    {
        return NotificationSettingResource::collection(NotificationSetting::getListOf(auth()->user()));
    }

    public function update(NotificationSettingRequest $request)
    {
        $settings = NotificationSetting::change(auth()->user(), $request->type, $request->boolean('is_enabled'));

        return $this->success(NotificationSettingResource::collection($settings));
    }
}
