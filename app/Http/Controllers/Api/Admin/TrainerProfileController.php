<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerProfileRequest;
use App\Http\Resources\TrainerProfileResource;
use App\Models\TrainerProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 트레이너 프로필 관리. 프로필은 트레이너 가입 때 생기고 트레이너 계정과 한 행이라 등록, 삭제가 없다.
 * 자격증은 관리자 자격증 API 에서 고친다
 */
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

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (TrainerProfileRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return TrainerProfileResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(TrainerProfile $trainerProfile)
    {
        return $this->success(TrainerProfileResource::make(self::loadDetail($trainerProfile)));
    }

    /*
     * 보낸 칸을 저장한다. 사진 칸은 보낸 목록으로 맞춘다 (남길 사진은 {id, name, url}).
     * 전문분야, 사진 칸은 트레이너 저장과 같이 요청에 없으면 그대로 두고 빈 값이면 비운다 (정해야할것 06-10)
     */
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
