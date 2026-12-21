<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PtTicketRequest;
use App\Http\Resources\PtTicketResource;
use App\Models\PtTicket;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('expired_on', '>=', Carbon::parse($request->started_at)->toDateString());
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('expired_on', '<=', Carbon::parse($request->ended_at)->toDateString());
            });

        $this->sortByRequest($query, $request);

        return PtTicketResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtTicket $ptTicket)
    {
        return $this->success(PtTicketResource::make($ptTicket->load(['center', 'centerUser', 'trainer'])));
    }

    public function update(PtTicketRequest $request, PtTicket $ptTicket)
    {
        $rejectedMessage = DB::transaction(function () use ($request, $ptTicket) {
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
