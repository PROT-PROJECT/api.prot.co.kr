<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsultationStatus;
use App\Http\Requests\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Consultation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ConsultationController extends ApiController
{
    public function availableTimes()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $days = collect(range(0, Consultation::APPLY_DAYS - 1))->map(function (int $offset) use ($centerUser) {
            $date = today()->addDays($offset);

            return [
                'date' => $date->toDateString(),
                'hours' => Consultation::getAvailableHours($centerUser->center, $date),
            ];
        });

        return $this->success($days->all());
    }

    public function store(ConsultationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $center = $centerUser->center;
        $visitedAt = Carbon::parse("{$request->visit_date} {$request->visit_time}");

        $result = DB::transaction(function () use ($request, $centerUser, $center, $visitedAt) {
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            if ($visitedAt->lt(now())) {
                return '지난 시간은 신청할 수 없습니다.';
            }

            if ($visitedAt->copy()->startOfDay()->gte(today()->addDays(Consultation::APPLY_DAYS))) {
                return '오늘부터 7일 안의 시간만 신청할 수 있습니다.';
            }

            if (!in_array($request->visit_time, Consultation::getOpenHours($center, $visitedAt), true)) {
                return '상담 시간이 아닙니다.';
            }

            if (in_array($request->visit_time, Consultation::getOccupiedHours($center, $visitedAt), true)) {
                return '이미 신청된 시간입니다. 다른 시간을 골라 주세요.';
            }

            if ($centerUser->consultations()->occupyingSlot()->upcoming()->exists()) {
                return '이미 신청한 상담이 있습니다.';
            }

            return Consultation::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'purpose' => $request->purpose,
                'visited_at' => $visitedAt->format('Y-m-d H:i:s'),
                'description' => $request->description,
                'status' => ConsultationStatus::PENDING,
            ]);
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(ConsultationResource::make($result->refresh()));
    }
}
