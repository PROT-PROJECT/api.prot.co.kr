<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AppInstallRequest;
use App\Models\AppInstall;

class AppInstallController extends ApiController
{
    public function store(AppInstallRequest $request)
    {
        AppInstall::query()->create(['platform' => $request->platform]);

        return $this->success();
    }
}
