<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PtTicketRequest;
use App\Http\Resources\PtTicketResource;
use App\Models\PtTicket;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 회원이 가진 PT 이용권 관리. 이용권은 예약 수락(07)과 대표 회원 등록(11)이 만들어 등록이 없다.
 * 기간만 고치고 이름, 횟수, 가격, 담당 트레이너, 결제는 바꾸지 않는다. 공용 PATCH /api/admin/update 는 이용권을 막는다
 */
class PtTicketController extends ApiController
{
    public function index(PtTicketRequest $request)
    {
        $query = PtTicket::query()
            ->with(['center', 'centerUser', 'trainer'])
            ->withUsedCount()
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('center_user_id'), function (Builder $query) use ($request) {
                $query->where('center_user_id', $request->center_user_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            // 만료일은 날짜 칸이라 날짜 글자로 비교한다
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('expired_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('expired_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (PtTicketRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return PtTicketResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtTicket $ptTicket)
    {
        return $this->success(PtTicketResource::make($ptTicket->load(['center', 'centerUser', 'trainer'])));
    }

    /*
     * 예약 수락은 이용권 행을 잡고 기간 안인지 다시 보므로 고친 기간이 그 뒤 수락에 쓰인다 (07)
     * 새 기간 밖에 끝나지 않은 수업이 남으면 막는다. 기간이 지나면 회원앱 잔여 PT 에서 이용권이 빠지는데, 이미 잡힌 수업은 트레이너가 그대로 시작하고 정산에도 들어간다
     */
    public function update(PtTicketRequest $request, PtTicket $ptTicket)
    {
        $rejectedMessage = DB::transaction(function () use ($request, $ptTicket) {
            // 예약 수락(이용권 행을 잡고 수업을 만든다)과 줄을 서게 이용권 행을 잡은 뒤 수업을 본다
            $ptTicket = PtTicket::query()->lockForUpdate()->findOrFail($ptTicket->id);
            $startedOn = Carbon::parse($request->started_on)->toDateString();
            $expiredOn = Carbon::parse($request->expired_on)->toDateString();

            $hasLessonOutsidePeriod = $ptTicket->lessons()
                ->unfinished()
                ->where(function (Builder $query) use ($startedOn, $expiredOn) {
                    $query->where('scheduled_started_at', '<', $startedOn . ' 00:00:00')
                        ->orWhere('scheduled_started_at', '>', $expiredOn . ' 23:59:59');
                })
                ->exists();

            if ($hasLessonOutsidePeriod) {
                return '기간 밖에 예정된 수업이 있어 기간을 바꿀 수 없습니다.';
            }

            $ptTicket->update(['started_on' => $startedOn, 'expired_on' => $expiredOn]);

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(PtTicketResource::make($ptTicket->refresh()->load(['center', 'centerUser', 'trainer'])));
    }

    /*
     * soft delete. 수업과 결제는 남는다 (수업, 결제의 이용권 관계는 withTrashed)
     * 끝나지 않은 수업이 있는 이용권은 막는다. 그 수업은 트레이너가 그대로 시작하고 정산에도 들어가서, 대표 환불(예정 수업을 취소한다)이나 관리자 수업 취소로 먼저 정리한다.
     * 고른 이용권 중 하나라도 걸리면 하나도 지우지 않는다
     */
    public function destroy(PtTicketRequest $request)
    {
        $rejectedMessage = DB::transaction(function () use ($request) {
            $ptTickets = PtTicket::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            if ($ptTickets->contains(fn (PtTicket $ptTicket) => $ptTicket->lessons()->unfinished()->exists())) {
                return '예정된 수업이 있는 이용권은 삭제할 수 없습니다.';
            }

            $ptTickets->each->delete();

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
