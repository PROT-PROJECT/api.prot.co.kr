<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\Weekday;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterHourRequest;
use App\Http\Resources\CenterHourResource;
use App\Models\Center;
use App\Models\CenterHour;
use Illuminate\Support\Facades\DB;

// 지금 센터의 요일별 시간 8줄. 운영 시간(설정 헬스장 정보)과 상담 시간(상담 시간 설정 모달, 05)을 type 으로 나눠 같이 맡는다
class CenterHourController extends ApiController
{
    public function index(CenterHourRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        return CenterHourResource::collection($this->getHours($center, $request->type));
    }

    /** 8줄 한번에 저장. 휴무가 아닌 줄은 시작이 끝보다 빨라야 하고 자정을 넘기는 시간은 받지 않는다 (정해야할것 02-H)
     */
    public function update(CenterHourRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        // 휴무인 줄은 휴무를 켜도 칸 값이 남아 순서를 보지 않는다. 시간은 HH:MM 글자라 글자끼리 견준다
        $invalidHour = collect($request->hours)
            ->first(fn (array $hour) => !filter_var($hour['is_closed'], FILTER_VALIDATE_BOOLEAN) && $hour['start_time'] >= $hour['end_time']);

        if ($invalidHour) {
            return $this->failed(Weekday::getLabel($invalidHour['day']) . ' 시작 시간은 끝 시간보다 빨라야 합니다.');
        }

        DB::transaction(function () use ($center, $request) {
            // 센터를 만들 때 줄이 빠졌어도 채운다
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
