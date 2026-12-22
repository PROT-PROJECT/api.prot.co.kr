<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterTrainerRequest;
use App\Http\Resources\CenterTrainerResource;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

// 트레이너 소속 관리. 소속은 트레이너가 코드나 검색으로 더해 등록이 없다
class CenterTrainerController extends ApiController
{
    public function index(CenterTrainerRequest $request)
    {
        $query = CenterTrainer::query()
            ->with(['center', 'trainer'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                $query->where('status', $request->status);
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (CenterTrainerRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return CenterTrainerResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(CenterTrainer $centerTrainer)
    {
        return $this->success(CenterTrainerResource::make($centerTrainer->load(['center', 'trainer'])));
    }

    /** 소속 상태, 입사일 수정. 퇴사로 바꾸면 트레이너의 지금 센터를 다시 정한다
     */
    public function update(CenterTrainerRequest $request, CenterTrainer $centerTrainer)
    {
        $result = DB::transaction(function () use ($request, $centerTrainer) {
            // 트레이너의 근무 센터 추가, 삭제와 줄을 서게 계정 행을 잡고, 잡은 뒤 다시 읽은 소속과 수업, 신청으로 확인하고 다시 읽은 지금 센터로 다시 정한다
            $trainer = $this->lockTrainer($centerTrainer);
            $centerTrainer = CenterTrainer::query()->findOrFail($centerTrainer->id);
            $isResigning = $request->status === CenterTrainerStatus::RESIGNED && $centerTrainer->status !== CenterTrainerStatus::RESIGNED;

            // 대표 퇴사 처리와 같이 예정 수업과 대기 신청이 있으면 막는다 (CenterTrainer::getResignRejectedMessage)
            $resignRejectedMessage = $isResigning ? $centerTrainer->getResignRejectedMessage() : null;

            if ($resignRejectedMessage) {
                return $resignRejectedMessage;
            }

            $centerTrainer->update([
                'status' => $request->status,
                'joined_on' => Carbon::parse($request->joined_on)->toDateString(),
            ]);

            CenterTrainer::reassignCurrentCenter($trainer);

            return $centerTrainer;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterTrainerResource::make($result->load(['center', 'trainer'])));
    }

    // 지운 행마다 트레이너의 지금 센터를 다시 정한다. 여러 요청이 계정 행을 같은 순서로 잡게 트레이너 순으로 지운다
    public function destroy(CenterTrainerRequest $request)
    {
        DB::transaction(function () use ($request) {
            CenterTrainer::query()
                ->whereIn('id', $request->ids)
                ->orderBy('trainer_id')
                ->orderBy('id')
                ->get()
                ->each(function (CenterTrainer $centerTrainer) {
                    $trainer = $this->lockTrainer($centerTrainer);

                    $centerTrainer->delete();
                    CenterTrainer::reassignCurrentCenter($trainer);
                });
        });

        return $this->success();
    }

    // 소속 트레이너의 계정 행을 잡고 다시 읽는다. 탈퇴한 트레이너도 지금 센터를 정리한다
    private function lockTrainer(CenterTrainer $centerTrainer): Trainer
    {
        return Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
    }
}
