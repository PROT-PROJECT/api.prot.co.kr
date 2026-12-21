<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterTrainerRequest;
use App\Http\Resources\CenterTrainerResource;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CenterTrainerController extends ApiController
{
    const NOT_MY_CENTER_TRAINER_MESSAGE = '자기 센터 트레이너만 관리할 수 있습니다.';

    const ERASED_TRAINER_NAME_MESSAGE = '탈퇴하고 7일이 지난 트레이너의 이름은 바꿀 수 없습니다.';

    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();
        $centerTrainerQuery = fn () => CenterTrainer::query()->where('center_id', $center->id);

        return $this->success([
            'total_count' => $centerTrainerQuery()->count(),
            'joined_this_month_count' => $centerTrainerQuery()->whereBetween('joined_on', [today()->startOfMonth()->toDateString(), today()->toDateString()])->count(),
            'status_counts' => collect(CenterTrainerStatus::getValues())
                ->mapWithKeys(fn (string $status) => [$status => $centerTrainerQuery()->where('status', $status)->count()]),
        ]);
    }

    public function index(CenterTrainerRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $centerTrainers = CenterTrainer::query()
            ->with('trainer')
            ->withBoardValues()
            ->where('center_id', $center->id)
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->where('status', $request->status))
            ->when($request->filled('word'), fn (Builder $wordQuery) => $wordQuery
                ->whereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->where('name', 'like', '%' . $request->word . '%')))
            ->orderByDesc('joined_on')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return CenterTrainerResource::collection($centerTrainers);
    }

    public function update(CenterTrainerRequest $request, CenterTrainer $centerTrainer)
    {
        if (!$this->isMyCenterTrainer($centerTrainer)) {
            return $this->failed(self::NOT_MY_CENTER_TRAINER_MESSAGE);
        }

        $result = DB::transaction(function () use ($request, $centerTrainer) {
            $trainer = Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
            $centerTrainer = CenterTrainer::query()->find($centerTrainer->id);

            if (!$centerTrainer) {
                return self::NOT_MY_CENTER_TRAINER_MESSAGE;
            }

            if ($trainer->isPersonalInfoErased() && $request->name !== $trainer->name) {
                return self::ERASED_TRAINER_NAME_MESSAGE;
            }

            $isResigning = $request->status === CenterTrainerStatus::RESIGNED && $centerTrainer->status !== CenterTrainerStatus::RESIGNED;
            $resignRejectedMessage = $isResigning ? $centerTrainer->getResignRejectedMessage() : null;

            if ($resignRejectedMessage) {
                return $resignRejectedMessage;
            }

            $trainer->update(['name' => $request->name]);
            $centerTrainer->update(['status' => $request->status]);
            CenterTrainer::reassignCurrentCenter($trainer);

            return $centerTrainer;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterTrainerResource::make($this->findBoardRow($result->id)));
    }

    public function destroy(CenterTrainer $centerTrainer)
    {
        if (!$this->isMyCenterTrainer($centerTrainer)) {
            return $this->failed(self::NOT_MY_CENTER_TRAINER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerTrainer) {
            $trainer = Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
            $centerTrainer = CenterTrainer::query()->find($centerTrainer->id);

            if (!$centerTrainer) {
                return null;
            }

            if ($centerTrainer->hasUnfinishedTicket() || $centerTrainer->hasUnfinishedLesson()) {
                return '담당 회원의 PT 가 남아 있어 삭제할 수 없습니다.';
            }

            if ($centerTrainer->hasAwaitingBooking()) {
                return '대기 중인 예약 신청이 있어 삭제할 수 없습니다.';
            }

            $centerTrainer->delete();
            CenterTrainer::reassignCurrentCenter($trainer);

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }

    private function isMyCenterTrainer(CenterTrainer $centerTrainer): bool
    {
        return $centerTrainer->center_id === $this->getCurrentCenterOrFail()->id;
    }

    private function findBoardRow(int $centerTrainerId): CenterTrainer
    {
        return CenterTrainer::query()->with('trainer')->withBoardValues()->findOrFail($centerTrainerId);
    }
}
