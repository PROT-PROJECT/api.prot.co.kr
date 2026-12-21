<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerRequest;
use App\Http\Resources\TrainerResource;
use App\Models\Trainer;
use Illuminate\Database\Eloquent\Builder;

class TrainerController extends ApiController
{
    public function index(TrainerRequest $request)
    {
        $query = Trainer::query()
            ->with('center')
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereAdminStatus($request->status));

        $this->filterAccounts($query, $request, ['trainer_code']);

        return TrainerResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Trainer $trainer)
    {
        return $this->success(TrainerResource::make($trainer->load(['center', 'consentRecords' => fn ($query) => $query->with('center')->latest('agreed_at')->latest('id')])));
    }

    public function update(TrainerRequest $request, Trainer $trainer)
    {
        $trainer->update($request->validated());

        return $this->success(TrainerResource::make($trainer->load('center')));
    }

    public function updateSuspension(TrainerRequest $request, Trainer $trainer)
    {
        $rejectedMessage = $trainer->changeSuspension($request->boolean('is_suspended'));

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    public function destroy(TrainerRequest $request)
    {
        Trainer::query()
            ->whereIn('id', $request->ids)
            ->get()
            ->each(fn (Trainer $trainer) => $trainer->delete());

        return $this->success();
    }
}
