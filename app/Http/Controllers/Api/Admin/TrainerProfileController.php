<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerProfileRequest;
use App\Http\Resources\TrainerProfileResource;
use App\Models\TrainerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TrainerProfileController extends ApiController
{
    public function index(TrainerProfileRequest $request)
    {
        $query = TrainerProfile::query()
            ->with('trainer')
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->whereHas('trainer', fn (Builder $trainerQuery) => $trainerQuery->where('name', 'like', '%' . $request->word . '%'));
            })
            ->when($request->filled('specialty'), function (Builder $query) use ($request) {
                $query->whereJsonContains('specialties', $request->specialty);
            })
            ->when($request->filled('career_range'), function (Builder $query) use ($request) {
                $query->whereCareerRange($request->career_range);
            });

        $this->sortByRequest($query, $request);

        return TrainerProfileResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(TrainerProfile $trainerProfile)
    {
        return $this->success(TrainerProfileResource::make(self::loadDetail($trainerProfile)));
    }

    public function update(TrainerProfileRequest $request, TrainerProfile $trainerProfile)
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $trainerProfile) {
            $trainerProfile->update([
                'career_started_year' => $data['career_started_year'] ?? null,
                'introduction' => $data['introduction'] ?? null,
                'one_line_introduction' => $data['one_line_introduction'] ?? null,
                ...(array_key_exists('specialties', $data) ? ['specialties' => $data['specialties'] ?: null] : []),
            ]);

            if (array_key_exists('photo_imgs', $data)) {
                $trainerProfile->photoImgs()->syncMedia($data['photo_imgs']);
            }
        });

        return $this->success(TrainerProfileResource::make(self::loadDetail($trainerProfile->refresh())));
    }

    private static function loadDetail(TrainerProfile $trainerProfile): TrainerProfile
    {
        return $trainerProfile->load([
            'trainer',
            'certificates' => fn ($certificateQuery) => $certificateQuery->orderByDesc('acquired_year')->orderBy('id'),
        ]);
    }
}
