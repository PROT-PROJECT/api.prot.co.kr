<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerCertificateRequest;
use App\Http\Resources\TrainerCertificateResource;
use App\Models\TrainerCertificate;
use Illuminate\Database\Eloquent\Builder;

class TrainerCertificateController extends ApiController
{
    public function index(TrainerCertificateRequest $request)
    {
        $query = TrainerCertificate::query()
            ->with('trainerProfile.trainer')
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $word = '%' . $request->word . '%';

                $query->where(fn (Builder $wordQuery) => $wordQuery
                    ->where('name', 'like', $word)
                    ->orWhere('issuer', 'like', $word)
                    ->orWhereHas('trainerProfile.trainer', fn (Builder $trainerQuery) => $trainerQuery->where('name', 'like', $word)));
            })
            ->when($request->filled('is_verified'), function (Builder $query) use ($request) {
                $request->boolean('is_verified') ? $query->whereNotNull('verified_at') : $query->whereNull('verified_at');
            });

        $this->sortByRequest($query, $request);

        return TrainerCertificateResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(TrainerCertificate $trainerCertificate)
    {
        return $this->success(TrainerCertificateResource::make($trainerCertificate->load('trainerProfile.trainer')));
    }

    public function update(TrainerCertificateRequest $request, TrainerCertificate $trainerCertificate)
    {
        $trainerCertificate->update($request->validated());

        return $this->success(TrainerCertificateResource::make($trainerCertificate->load('trainerProfile.trainer')));
    }

    public function destroy(TrainerCertificateRequest $request)
    {
        TrainerCertificate::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
