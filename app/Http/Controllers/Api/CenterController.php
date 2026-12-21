<?php

namespace App\Http\Controllers\Api;

use App\Enums\LocationUsageType;
use App\Http\Requests\CenterRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\LocationUsage;
use Illuminate\Database\Eloquent\Builder;

class CenterController extends ApiController
{
    public function index(CenterRequest $request)
    {
        [$latitude, $longitude] = $request->getLocation();

        if ($request->boolean('is_device_location')) {
            LocationUsage::record(LocationUsageType::NEARBY_CENTERS, $latitude);
        }

        $centers = Center::query()
            ->whereUsable()
            ->with(['operationHours', 'todayOperationHour'])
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
