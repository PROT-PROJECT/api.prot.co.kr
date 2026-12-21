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

        $this->sortByRequest($query, $request);

        return CenterTrainerResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(CenterTrainer $centerTrainer)
    {
        return $this->success(CenterTrainerResource::make($centerTrainer->load(['center', 'trainer'])));
    }

    public function update(CenterTrainerRequest $request, CenterTrainer $centerTrainer)
    {
        $result = DB::transaction(function () use ($request, $centerTrainer) {
            $trainer = $this->lockTrainer($centerTrainer);
            $centerTrainer = CenterTrainer::query()->findOrFail($centerTrainer->id);
            $isResigning = $request->status === CenterTrainerStatus::RESIGNED && $centerTrainer->status !== CenterTrainerStatus::RESIGNED;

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

    private function lockTrainer(CenterTrainer $centerTrainer): Trainer
    {
        return Trainer::withTrashed()->lockForUpdate()->findOrFail($centerTrainer->trainer_id);
    }
}
