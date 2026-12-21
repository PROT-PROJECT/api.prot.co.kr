<?php

namespace App\Http\Controllers\Api;

use App\Enums\LocationUsageType;
use App\Http\Requests\InquiryRequest;
use App\Http\Resources\CenterResource;
use App\Http\Resources\InquiryResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Inquiry;
use App\Models\LocationUsage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class InquiryController extends ApiController
{
    public function centers(InquiryRequest $request)
    {
        $user = auth()->user();
        [$latitude, $longitude] = $request->getLocation();
        LocationUsage::record(LocationUsageType::CENTER_DISTANCES, $latitude);
        $linkedQuery = fn (Builder $centerUserQuery) => $centerUserQuery->where('user_id', $user->id);
        $currentCenterId = $user->getCurrentCenterId();

        $centers = Center::query()
            ->whereUsable()
            ->whereHas('centerUsers', $linkedQuery)
            ->withMax(['centerUsers as last_joined_on' => $linkedQuery], 'joined_on')
            ->with(['operationHours', 'todayOperationHour'])
            ->when($currentCenterId !== null, fn (Builder $currentQuery) => $currentQuery->orderByRaw('centers.id = ? desc', [$currentCenterId]))
            ->orderByDesc('last_joined_on')
            ->orderBy('id')
            ->get();

        $centers->each(fn (Center $center) => $center->distance = $center->distanceFrom($latitude, $longitude));

        return $this->success(CenterResource::collection($centers));
    }

    public function summary()
    {
        $inquiryQuery = fn () => Inquiry::query()->whereWrittenBy(auth()->user());

        return $this->success([
            'total_count' => $inquiryQuery()->count(),
            'answered_count' => $inquiryQuery()->answered()->count(),
            'pending_count' => $inquiryQuery()->pending()->count(),
        ]);
    }

    public function index(InquiryRequest $request)
    {
        $inquiries = Inquiry::query()
            ->whereWrittenBy(auth()->user())
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return InquiryResource::collection($inquiries);
    }

    public function store(InquiryRequest $request)
    {
        $data = $request->validated();
        $center = Center::query()->find($data['center_id']);
        $centerUser = $center
            ? CenterUser::query()->where('center_id', $center->id)->where('user_id', auth()->id())->first()
            : null;

        if (!$centerUser) {
            return $this->failed(Center::NOT_SELECTED_MESSAGE);
        }

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        $inquiry = DB::transaction(function () use ($data, $request, $centerUser) {
            if (!CenterUser::query()->lockForUpdate()->find($centerUser->id)) {
                return null;
            }

            $inquiry = Inquiry::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'type' => $data['type'],
                'title' => $data['title'],
                'description' => $data['description'],
                'is_anonymous' => $request->boolean('is_anonymous') ? 1 : 0,
            ]);

            $inquiry->photoImgs()->syncMedia($data['photo_imgs'] ?? null);

            return $inquiry;
        });

        if (!$inquiry) {
            return $this->failed(Center::NOT_SELECTED_MESSAGE);
        }

        return $this->success(InquiryResource::make($inquiry->refresh()->load('center')));
    }
}
