<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\GrowthRequest;
use App\Http\Resources\MemberGrowthResource;
use App\Models\User;
use App\Services\MemberGrowth;

class GrowthController extends ApiController
{
    public function show()
    {
        $user = auth()->user();

        return $this->success(MemberGrowthResource::make(['user' => $user, 'growth' => MemberGrowth::of($user)]));
    }

    public function updateRepresentativeTitle(GrowthRequest $request)
    {
        $user = auth()->user();
        $growth = MemberGrowth::of($user);

        if (!$growth->hasEarned($request->representative_title)) {
            return $this->failed('아직 얻지 않은 칭호입니다.');
        }

        $user->update(['representative_title' => $request->representative_title]);

        return $this->success(MemberGrowthResource::make(['user' => $user, 'growth' => $growth]));
    }
}
