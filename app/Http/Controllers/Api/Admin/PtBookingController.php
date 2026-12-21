<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PtBookingRequest;
use App\Http\Resources\PtBookingResource;
use App\Models\Lesson;
use App\Models\Payment;
use App\Models\PtBooking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PtBookingController extends ApiController
{
    public function index(PtBookingRequest $request)
    {
        $query = PtBooking::query()
            ->with(['trainer', 'center', 'centerUser'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                $query->where('status', $request->status);
            })
            ->whereWithinDays('scheduled_started_at', $request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request);

        return PtBookingResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtBooking $ptBooking)
    {
        return $this->success(PtBookingResource::make($ptBooking->load(['trainer', 'center', 'centerUser'])));
    }

    public function update(PtBookingRequest $request, PtBooking $ptBooking)
    {
        $ptBooking->update($request->safe()->only(['purposes', 'description']));

        return $this->success(PtBookingResource::make($ptBooking->refresh()->load(['trainer', 'center', 'centerUser'])));
    }

    public function destroy(PtBookingRequest $request)
    {
        $rejectedMessage = DB::transaction(function () use ($request) {
            $ptBookings = PtBooking::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();
            $hasLesson = Lesson::query()->whereIn('pt_booking_id', $ptBookings->modelKeys())->exists();

            if ($hasLesson || $ptBookings->contains('status', PtBookingStatus::ACCEPTED)) {
                return '수업이 생긴 신청은 지울 수 없습니다.';
            }

            if (Payment::query()->whereIn('pt_booking_id', $ptBookings->modelKeys())->where('status', PaymentStatus::PAID)->exists()) {
                return '결제한 신청은 지울 수 없습니다. 반려나 취소로 환불된 뒤에 지워주세요.';
            }

            PtBooking::query()->whereKey($ptBookings->modelKeys())->delete();

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
