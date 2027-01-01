<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\MembershipPauseRequest;
use App\Http\Resources\MembershipPauseResource;
use App\Models\CenterUser;
use App\Models\MembershipPause;
use App\Services\Notifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 대표의 휴회 승인, 거절, 직접 등록. 지금 센터 회원만 다룬다
class MembershipPauseController extends ApiController
{
    const NOT_CURRENT_CENTER_MESSAGE = '지금 센터의 회원만 처리할 수 있습니다.';

    const DECIDED_MESSAGE = '이미 처리한 신청이에요.';

    public function index(Request $request)
    {
        $pauses = MembershipPause::query()
            ->with('centerUser')
            ->where('center_id', $this->getCurrentCenterOrFail()->id)
            ->when($request->filled('center_user_id'), fn ($query) => $query->where('center_user_id', (int) $request->center_user_id))
            ->orderByRaw('case when status = ? then 0 else 1 end', [MembershipPause::PENDING])
            ->latest('id')
            ->paginate(30);

        // 직접 등록 화면에 어느 회원인지 보여 준다
        $centerUser = $request->filled('center_user_id') ? $this->findCenterUser((int) $request->center_user_id) : null;

        return MembershipPauseResource::collection($pauses)->additional(['member_name' => $centerUser?->name]);
    }

    public function preview(MembershipPauseRequest $request)
    {
        $centerUser = $this->findCenterUser((int) $request->center_user_id);

        if (!$centerUser) {
            return $this->failed(self::NOT_CURRENT_CENTER_MESSAGE);
        }

        return $this->success(MembershipPause::preview($centerUser, $request->started_on, $request->ended_on));
    }

    // 신청 승인 전에 보여 주는 내용
    public function show(MembershipPause $membershipPause)
    {
        if ($membershipPause->center_id !== $this->getCurrentCenterOrFail()->id) {
            return $this->failed(self::NOT_CURRENT_CENTER_MESSAGE);
        }

        return $this->success(MembershipPause::preview($membershipPause->centerUser, $membershipPause->started_on, $membershipPause->ended_on, $membershipPause->id));
    }

    // 직접 등록은 바로 승인한다
    public function store(MembershipPauseRequest $request)
    {
        $centerUser = $this->findCenterUser((int) $request->center_user_id);

        if (!$centerUser) {
            return $this->failed(self::NOT_CURRENT_CENTER_MESSAGE);
        }

        $pause = new MembershipPause([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'status' => MembershipPause::PENDING,
            'started_on' => $request->started_on,
            'ended_on' => $request->ended_on,
            'retro_reason' => $request->started_on < today()->toDateString() ? $request->retro_reason : null,
        ]);

        // 거절되면 방금 만든 행까지 남기지 않는다
        $bookingIds = MembershipPause::getOpenBookingIds($pause->center_user_id);
        $rejectedMessage = DB::transaction(function () use ($pause, $bookingIds) {
            MembershipPause::lockBookings($bookingIds);
            CenterUser::query()->whereKey($pause->center_user_id)->lockForUpdate()->first();
            $message = MembershipPause::getRejectedMessage($pause->centerUser, $pause->started_on, $pause->ended_on);

            if ($message) {
                return $message;
            }

            $pause->save();

            return $pause->approve();
        });

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success(MembershipPauseResource::make($pause->load('centerUser')));
    }

    public function approve(MembershipPause $membershipPause)
    {
        return $this->decide($membershipPause, fn (MembershipPause $pause) => $pause->approve());
    }

    public function reject(Request $request, MembershipPause $membershipPause)
    {
        $request->validate(['reason' => ['required', 'string', 'max:200']]);

        return $this->decide($membershipPause, function (MembershipPause $pause) use ($request) {
            $pause->update(['status' => MembershipPause::REJECTED, 'reject_reason' => $request->reason, 'decided_at' => now()]);
            Notifier::send([$pause->centerUser->user], NotificationType::PAUSE_DECIDED, '휴회가 거절됐어요', $request->reason);
            $items = MembershipPause::getExtensions($pause->centerUser, $pause->started_on, $pause->ended_on);
            Notifier::send($pause->getTrainers($items)->concat($pause->getAssignedTrainers())->unique('id'), NotificationType::MEMBER_PAUSED, '휴회 거절', "{$pause->centerUser->name} 회원의 휴회 신청이 거절됐어요");

            return null;
        });
    }

    // 잠그고 다시 읽어 대기 중일 때만 처리한다 (같은 승인을 두 번 보내도 한 번만 된다)
    private function decide(MembershipPause $membershipPause, callable $action)
    {
        if ($membershipPause->center_id !== $this->getCurrentCenterOrFail()->id) {
            return $this->failed(self::NOT_CURRENT_CENTER_MESSAGE);
        }

        $bookingIds = MembershipPause::getOpenBookingIds($membershipPause->center_user_id);
        $result = DB::transaction(function () use ($membershipPause, $action, $bookingIds) {
            MembershipPause::lockBookings($bookingIds);
            $pause = MembershipPause::query()->lockForUpdate()->findOrFail($membershipPause->id);

            if ($pause->status !== MembershipPause::PENDING) {
                return self::DECIDED_MESSAGE;
            }

            return $action($pause) ?? $pause;
        });

        return is_string($result) ? $this->failed($result) : $this->success(MembershipPauseResource::make($result->load('centerUser')));
    }

    private function findCenterUser(int $centerUserId): ?CenterUser
    {
        return CenterUser::query()->where('center_id', $this->getCurrentCenterOrFail()->id)->find($centerUserId);
    }
}
