<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Http\Requests\MembershipPauseRequest;
use App\Http\Resources\MembershipPauseResource;
use App\Models\CenterUser;
use App\Models\MembershipPause;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;

// 회원의 휴회 신청
class MembershipPauseController extends ApiController
{
    public function index()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $pauses = MembershipPause::query()->where('center_user_id', $centerUser->id)->latest('id')->get();

        // 신청 화면의 남은 한도
        return MembershipPauseResource::collection($pauses)->additional([
            'limits' => MembershipPause::getLimits($centerUser, today()->toDateString()),
        ]);
    }

    public function preview(MembershipPauseRequest $request)
    {
        return $this->success(MembershipPause::preview($this->getCurrentCenterUserOrFail(), $request->started_on, $request->ended_on));
    }

    public function store(MembershipPauseRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $result = DB::transaction(function () use ($request, $centerUser) {
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $rejectedMessage = MembershipPause::getRejectedMessage($centerUser, $request->started_on, $request->ended_on);

            if ($rejectedMessage) {
                return $rejectedMessage;
            }

            $pause = MembershipPause::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'status' => MembershipPause::PENDING,
                'started_on' => $request->started_on,
                'ended_on' => $request->ended_on,
            ]);

            Notifier::sendToOwner($centerUser->center, NotificationType::OWNER_PAUSE_REQUESTED, '휴회 신청', "{$centerUser->name} 회원이 휴회를 신청했어요", $pause);

            return $pause;
        });

        return is_string($result) ? $this->failed($result) : $this->success(MembershipPauseResource::make($result));
    }

    // 조기 해제
    public function release(MembershipPause $membershipPause)
    {
        if ($membershipPause->center_user_id !== $this->getCurrentCenterUserOrFail()->id) {
            return $this->failed('내 휴회만 해제할 수 있어요.');
        }

        $result = DB::transaction(function () use ($membershipPause) {
            $pause = MembershipPause::query()->lockForUpdate()->findOrFail($membershipPause->id);

            return $pause->release() ?? $pause;
        });

        return is_string($result) ? $this->failed($result) : $this->success(MembershipPauseResource::make($result));
    }
}
