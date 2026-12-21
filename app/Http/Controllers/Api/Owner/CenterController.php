<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterRequest;
use App\Http\Resources\CenterResource;
use App\Http\Resources\OwnerResource;
use App\Models\Center;
use App\Models\CenterFacility;
use App\Services\BusinessNumberChecker;
use Illuminate\Support\Facades\DB;

class CenterController extends ApiController
{
    public function index()
    {
        $centers = Center::query()
            ->with('subscription.latestPayment')
            ->where('owner_id', auth()->id())
            ->orderBy('id')
            ->get();

        return CenterResource::collection($centers);
    }

    public function store(CenterRequest $request, BusinessNumberChecker $checker)
    {
        $data = $request->validated();

        $rejectedMessage = $checker->getRejectedMessage($data['business_number']);
        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        $owner = auth()->user();

        DB::transaction(fn () => $owner->addCenter($data));

        return $this->success(OwnerResource::make($owner->ignoreRequestedCenter()->load('center')));
    }

    public function select(Center $center)
    {
        $owner = auth()->user();

        if (!$owner->canUseCenter($center)) {
            return $this->failed('내 헬스장만 선택할 수 있습니다.');
        }

        $owner->update(['center_id' => $center->id]);

        return $this->success(OwnerResource::make($owner->ignoreRequestedCenter()->load('center')));
    }

    public function show()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->load(['facilities', 'tossKey', 'subscription.latestPayment'])->loadCount(['centerUsers', 'centerTrainers']);

        return $this->success(CenterResource::make($center));
    }

    public function reissueCheckInCode()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->update(['check_in_code' => Center::generateCheckInCode()]);

        return $this->success(CenterResource::make($center));
    }

    public function update(CenterRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $data = $request->validated();

        DB::transaction(function () use ($center, $data) {
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            $center->update(collect($data)->only(['name', 'contact', 'address', 'latitude', 'longitude', 'introduction'])->all());

            $this->syncFacilities($center, $data['facilities'] ?? []);

            $center->logoImg()->syncMedia($data['logo_img'] ?? null);
            $center->photoImgs()->syncMedia($data['photo_imgs'] ?? null);
        });

        return $this->success(CenterResource::make($center->load('facilities')));
    }

    private function syncFacilities(Center $center, array $names): void
    {
        CenterFacility::query()->where('center_id', $center->id)->delete();

        collect($names)->values()->each(fn (string $name, int $index) => CenterFacility::query()->create([
            'center_id' => $center->id,
            'name' => $name,
            'order' => $index + 1,
        ]));
    }
}
