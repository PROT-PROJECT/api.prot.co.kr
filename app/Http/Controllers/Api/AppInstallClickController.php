<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AppInstallClickRequest;
use App\Models\AppInstallClick;
use App\Models\Center;

class AppInstallClickController extends ApiController
{
    public function store(AppInstallClickRequest $request)
    {
        $centerId = $request->filled('center_id') ? Center::query()->whereKey($request->integer('center_id'))->value('id') : null;

        AppInstallClick::query()->create([
            'center_id' => $centerId,
            'device_os' => $request->device_os,
        ]);

        return $this->success();
    }
}
