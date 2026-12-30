<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Services\Notifier;
use App\Enums\ConsultationStatus;
use App\Http\Requests\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Consultation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/*
 * 회원 상담신청 (날짜 칸과 시간 버튼, 문의하기). 회원은 지금 센터 명부 행으로 신청하고 요청에서 센터를 받지 않는다.
 * 회원은 신청 내역에서 자기 신청과 결과(대기, 승인, 반려)를 본다. 취소는 없다
 */
class ConsultationController extends ApiController
{
    /** 오늘부터 APPLY_DAYS 일, 날짜마다 신청할 수 있는 시. 시가 없는 날은 프론트가 마감으로 그린다. 시간 새로고침도 이 API 를 다시 부른다
     */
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

    /** 지금 센터에 넣은 내 상담 신청. 최근에 신청한 것부터
     */
    public function index(Request $request)
    {
        $consultations = $this->getCurrentCenterUserOrFail()->consultations()
            ->with('center')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 20);

        return ConsultationResource::collection($consultations);
    }

    // 알림에서 들어오면 지금 센터가 다를 수 있어 센터가 아니라 내 계정의 신청인지만 본다
    public function show(Consultation $consultation)
    {
        if ($consultation->centerUser->user_id !== auth()->id()) {
            return $this->failed('본인 상담 신청이 아닙니다.');
        }

        return $this->success(ConsultationResource::make($consultation->load('center')));
    }

    /** 상담 신청. 대표 웹 알림 목록에도 남긴다
     */
    public function store(ConsultationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $center = $centerUser->center;
        $visitedAt = Carbon::parse("{$request->visit_date} {$request->visit_time}");

        $result = DB::transaction(function () use ($request, $centerUser, $center, $visitedAt) {
            /*
             * 잠그는 순서는 명부 행, 센터다 (체크인, PT 예약 신청, 운동 시작과 같다). 센터를 먼저 잡으면 상담을 넣을 때 외래 키 검사가 명부 행을 잡아
             * 같은 회원의 체크인 등과 반대 순서가 되고 MySQL 이 교착으로 한쪽을 되돌린다.
             * 명부 행은 한 회원이 두 시를 동시에 신청하는 것을, 센터 행은 두 회원이 같은 시를 동시에 신청하는 것을 줄 세운다.
             * 두 잠금이 트랜잭션의 첫 조회라 잠금을 기다린 뒤의 확인이 앞 요청이 만든 상담을 본다
             */
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            if ($visitedAt->lt(now())) {
                return '지난 시간은 신청할 수 없습니다.';
            }

            if ($visitedAt->copy()->startOfDay()->gte(today()->addDays(Consultation::APPLY_DAYS))) {
                return '오늘부터 ' . Consultation::APPLY_DAYS . '일 안의 시간만 신청할 수 있습니다.';
            }

            if (!in_array($request->visit_time, Consultation::getOpenHours($center, $visitedAt), true)) {
                return '상담 시간이 아닙니다.';
            }

            if (in_array($request->visit_time, Consultation::getOccupiedHours($center, $visitedAt), true)) {
                return '이미 신청된 시간입니다. 다른 시간을 골라 주세요.';
            }

            // 방문이 지났거나 반려된 상담만 있으면 새로 신청한다 (정해야할것 05-3)
            if ($centerUser->consultations()->occupyingSlot()->upcoming()->exists()) {
                return '이미 신청한 상담이 있습니다.';
            }

            $consultation = Consultation::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'purpose' => $request->purpose,
                'visited_at' => $visitedAt->format('Y-m-d H:i:s'),
                'description' => $request->description,
                'status' => ConsultationStatus::PENDING,
            ]);

            Notifier::sendToOwner($center, NotificationType::OWNER_CONSULTATION_REQUESTED, 'PT 상담 신청이 들어왔습니다.', $centerUser->name, $consultation);

            return $consultation;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(ConsultationResource::make($result->refresh()));
    }
}
