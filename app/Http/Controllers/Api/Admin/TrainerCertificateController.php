<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\TrainerCertificateRequest;
use App\Http\Resources\TrainerCertificateResource;
use App\Models\TrainerCertificate;
use Illuminate\Database\Eloquent\Builder;

// 트레이너 자격증 관리와 인증. 자격증은 트레이너가 프로필 저장으로 만들어 등록이 없다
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

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (TrainerCertificateRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return TrainerCertificateResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(TrainerCertificate $trainerCertificate)
    {
        return $this->success(TrainerCertificateResource::make($trainerCertificate->load('trainerProfile.trainer')));
    }

    // 자격증 수정과 인증 (verified_at 을 채우면 프로필에 배지가 보인다, 정해야할것 06-8)
    public function update(TrainerCertificateRequest $request, TrainerCertificate $trainerCertificate)
    {
        $trainerCertificate->update($request->validated());

        return $this->success(TrainerCertificateResource::make($trainerCertificate->load('trainerProfile.trainer')));
    }

    // 다른 모델이 참조하지 않아 행을 지운다
    public function destroy(TrainerCertificateRequest $request)
    {
        TrainerCertificate::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
