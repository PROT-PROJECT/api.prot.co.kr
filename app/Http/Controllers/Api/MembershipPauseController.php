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
        $pauses = MembershipPause::query()
            ->where('center_user_id', $this->getCurrentCenterUserOrFail()->id)
            ->latest('id')
            ->get();

        return MembershipPauseResource::collection($pauses);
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

            Notifier::sendToOwner($centerUser->center, NotificationType::OWNER_PAUSE_REQUESTED, '휴회 신청', "{$centerUser->name} 회원이 휴회를 신청했어요");

            return $pause;
        });

        return is_string($result) ? $this->failed($result) : $this->success(MembershipPauseResource::make($result));
    }
}
