<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\TossKeyRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterTossKey;
use Illuminate\Support\Facades\DB;

class TossKeyController extends ApiController
{
    public function update(TossKeyRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        DB::transaction(function () use ($center, $request) {
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            CenterTossKey::register($center, $request->client_key, $request->secret_key);
        });

        return $this->success(CenterResource::make($center->load('tossKey')));
    }

    public function destroy()
    {
        $center = $this->getCurrentCenterOrFail();

        DB::transaction(function () use ($center) {
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            CenterTossKey::unregister($center);

            if (!$center->load('tossKey')->receivesAppPayment()) {
                $center->update(['is_point_enabled' => 0]);
            }
        });

        return $this->success(CenterResource::make($center->load('tossKey')));
    }
}
