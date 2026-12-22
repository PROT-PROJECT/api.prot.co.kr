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

/*
 * PT 예약 신청 관리. 신청은 회원이 만들어 등록이 없다. 상태는 수락, 반려, 취소 흐름으로만 바뀌어(수업, 이용권 생성과 함께 움직인다)
 * 운동 목적과 요청 사항만 고친다. 공용 PATCH /api/admin/update 는 예약 신청을 막는다
 */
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

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (PtBookingRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return PtBookingResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtBooking $ptBooking)
    {
        return $this->success(PtBookingResource::make($ptBooking->load(['trainer', 'center', 'centerUser'])));
    }

    // 보낸 칸만 고친다. 상태, 시각, 상품은 보내도 바뀌지 않는다
    public function update(PtBookingRequest $request, PtBooking $ptBooking)
    {
        $ptBooking->update($request->safe()->only(['purposes', 'description']));

        return $this->success(PtBookingResource::make($ptBooking->refresh()->load(['trainer', 'center', 'centerUser'])));
    }

    /*
     * 승인된 신청이나 수업이 가리키는 신청이 하나라도 있으면 아무것도 지우지 않는다.
     * 승인 뒤 회원이 취소한 신청은 CANCELED 지만 그 수업이 신청을 가리켜(lessons.pt_booking_id 외래 키) 상태와 상관없이 수업으로 본다
     */
    public function destroy(PtBookingRequest $request)
    {
        $rejectedMessage = DB::transaction(function () use ($request) {
            // 트레이너 수락과 동시에 오면 신청 행 잠금으로 줄을 서서, 지우는 사이 승인된 신청을 지우지 않는다 (수락은 신청 행을 잡은 뒤 수업을 만든다)
            $ptBookings = PtBooking::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();
            $hasLesson = Lesson::query()->whereIn('pt_booking_id', $ptBookings->modelKeys())->exists();

            if ($hasLesson || $ptBookings->contains('status', PtBookingStatus::ACCEPTED)) {
                return '수업이 생긴 신청은 지울 수 없습니다.';
            }

            // 신청 때 토스페이먼츠로 결제하고 아직 환불하지 않은 신청은 지우면 결제가 남는다. 반려나 회원 취소로 환불된 뒤에 지운다 (사용자 지시 11-30)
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
