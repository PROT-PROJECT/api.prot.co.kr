<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\Weekday;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterHourRequest;
use App\Http\Resources\CenterHourResource;
use App\Models\Center;
use App\Models\CenterHour;
use Illuminate\Support\Facades\DB;

class CenterHourController extends ApiController
{
    public function index(CenterHourRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        return CenterHourResource::collection($this->getHours($center, $request->type));
    }

    public function update(CenterHourRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $invalidHour = collect($request->hours)
            ->first(fn (array $hour) => !filter_var($hour['is_closed'], FILTER_VALIDATE_BOOLEAN) && $hour['start_time'] >= $hour['end_time']);

        if ($invalidHour) {
            return $this->failed(Weekday::getLabel($invalidHour['day']) . ' 시작 시간은 끝 시간보다 빨라야 합니다.');
        }

        DB::transaction(function () use ($center, $request) {
            foreach ($request->hours as $hour) {
                CenterHour::query()->updateOrCreate(
                    ['center_id' => $center->id, 'type' => $request->type, 'day' => $hour['day']],
                    [
                        'start_time' => $hour['start_time'],
                        'end_time' => $hour['end_time'],
                        'is_closed' => filter_var($hour['is_closed'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                    ],
                );
            }
        });

        return $this->success(CenterHourResource::collection($this->getHours($center, $request->type)));
    }

    private function getHours(Center $center, string $type)
    {
        return CenterHour::sortByWeekday($center->hours()->where('type', $type)->get());
    }
}
