<?php

namespace App\Http\Controllers\Api;

use App\Enums\LocationUsageType;
use App\Http\Requests\CenterRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\LocationUsage;
use Illuminate\Database\Eloquent\Builder;

// 누구나 보는 센터 목록과 자세히보기 (회원 센터 선택, 길찾기, 트레이너 헬스장 추가 검색, 홈 센터명 시트). 가입 코드는 내려주지 않는다
class CenterController extends ApiController
{
    /** 센터 목록. 위치가 없으면 이름순, 있으면 가까운 순과 거리 (정해야할것 00-6). 이용요금을 결제하지 않아 이용할 수 없는 센터는 뺀다 (고객 답 12-14)
     */
    public function index(CenterRequest $request)
    {
        [$latitude, $longitude] = $request->getLocation();

        if ($request->boolean('is_device_location') && LocationUsage::isRefused()) {
            [$latitude, $longitude] = [null, null];
        }

        // 길찾기 지도는 고른 센터의 좌표로 주변 센터를 찾는다. 사람의 위치일 때만 이용 사실을 남긴다
        if ($request->boolean('is_device_location')) {
            LocationUsage::record(LocationUsageType::NEARBY_CENTERS, $latitude);
        }

        $centers = Center::query()
            ->whereUsable()
            ->with(['operationHours', 'todayOperationHour'])
            // 검색칸 placeholder 가 헬스장 이름이라 주소는 찾지 않는다
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            })
            ->when(
                $latitude !== null,
                fn (Builder $query) => $query->nearest($latitude, $longitude),
                fn (Builder $query) => $query->orderBy('name')->orderBy('id')
            )
            ->paginate($request->per_page ?? 10);

        $centers->each(fn (Center $center) => $center->distance = $center->distanceFrom($latitude, $longitude));

        return CenterResource::collection($centers);
    }

    /** 센터 자세히보기. 운영 시간, 상담 시간, 편의시설, 노출한 회원권 상품을 싣는다
     */
    public function show(CenterRequest $request, Center $center)
    {
        $center->load([
            'operationHours',
            'todayOperationHour',
            'consultationHours',
            'facilities',
            'membershipProducts' => fn ($query) => $query->where('is_visible', 1)->ordered(),
        ]);

        $center->distance = $center->distanceFrom(...$request->getLocation());

        return $this->success(CenterResource::make($center));
    }
}
