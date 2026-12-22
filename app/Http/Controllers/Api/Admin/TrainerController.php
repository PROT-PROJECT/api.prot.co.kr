<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerRequest;
use App\Http\Resources\TrainerResource;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;

// 트레이너 계정 관리 (회원 계정은 UserController, 대표 계정은 OwnerController). 계정은 가입으로만 생겨 등록이 없다
class TrainerController extends ApiController
{
    public function index(TrainerRequest $request)
    {
        // 상태(status)는 활동 중, 정지, 탈퇴다. 보내지 않으면 탈퇴하지 않은 계정이 모두 온다 (다른 관리자 목록의 트레이너 필터)
        $query = Trainer::query()
            ->with('center')
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereAdminStatus($request->status));

        // 지금 센터, 검색어(이름, 휴대폰, 트레이너 코드), 가입일, 정렬. 정렬 칸은 TrainerRequest 의 order_by 로 거른다
        $this->filterAccounts($query, $request, ['trainer_code']);

        return TrainerResource::collection($query->paginate($request->per_page ?? 10));
    }

    // 탈퇴한 계정도 연다 (라우트 withTrashed)
    public function show(Trainer $trainer)
    {
        return $this->success(TrainerResource::make($trainer->load(['center', 'consentRecords' => fn ($query) => $query->with('center')->latest('agreed_at')->latest('id')])));
    }

    public function update(TrainerRequest $request, Trainer $trainer)
    {
        $trainer->update($request->validated());

        return $this->success(TrainerResource::make($trainer->load('center')));
    }

    // 이용 정지와 정지 해제 (Trainer::changeSuspension). 탈퇴한 계정도 정지해서 재가입을 막을 수 있다 (라우트 withTrashed)
    public function updateSuspension(TrainerRequest $request, Trainer $trainer)
    {
        $rejectedMessage = $trainer->changeSuspension($request->boolean('is_suspended'));

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    // 탈퇴 처리 (soft delete). 기기 토큰은 deleted 이벤트가 지운다 (ReceivesNotifications). 트레이너는 탈퇴 사유가 없다
    public function destroy(TrainerRequest $request)
    {
        Trainer::query()
            ->whereIn('id', $request->ids)
            ->get()
            ->each(fn (Trainer $trainer) => $trainer->delete());

        return $this->success();
    }
}
