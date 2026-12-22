<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Consultation;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

/*
 * 상담 신청 관리. 상담은 회원이 신청한 것만 있어 등록이 없다. 상태를 포함한 칸은 이 수정 API 로 바꾸고
 * 공용 PATCH /api/admin/update 는 상담 신청을 막는다 (목록 토글 칸이 없다, 정해야할것 00-20)
 */
class ConsultationController extends ApiController
{
    public function index(ConsultationRequest $request)
    {
        // 상태, 방문 목적, 회원 이름, 신청일 기간은 대표 목록과 같은 거르기다
        $query = Consultation::query()
            ->with('centerUser')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('name', $request->word));
            })
            ->filterBy(Arr::except($request->validated(), 'word'));

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (ConsultationRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return ConsultationResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Consultation $consultation)
    {
        return $this->success(ConsultationResource::make($consultation->load('centerUser')));
    }

    // 데이터를 바로잡는 수정이라 시간 겹침과 상담 시간은 보지 않고 알림도 보내지 않는다. 센터, 신청한 회원은 바꾸지 않는다
    public function update(ConsultationRequest $request, Consultation $consultation)
    {
        $consultation->update([
            'purpose' => $request->purpose,
            'visited_at' => Carbon::parse($request->visited_at)->format('Y-m-d H:i:s'),
            'description' => $request->description,
            'status' => $request->status,
            'reject_reason' => $request->reject_reason,
        ]);

        return $this->success(ConsultationResource::make($consultation->refresh()->load('centerUser')));
    }

    // 다른 모델이 참조하지 않아 행을 지운다 (수락, 반려 알림은 목록에 남고 가리키는 행만 없어진다)
    public function destroy(ConsultationRequest $request)
    {
        Consultation::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
