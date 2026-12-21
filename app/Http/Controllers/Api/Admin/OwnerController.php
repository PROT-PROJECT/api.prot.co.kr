<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\OwnerRequest;
use App\Http\Resources\OwnerResource;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\Owner;
use App\Services\SubscriptionBilling;
use Illuminate\Support\Facades\DB;

class OwnerController extends ApiController
{
    public function index(OwnerRequest $request)
    {
        $query = Owner::query()->with('center');

        $this->filterAccounts($query, $request, ['email']);

        return OwnerResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Owner $owner)
    {
        return $this->success(OwnerResource::make($owner->load('center')));
    }

    public function update(OwnerRequest $request, Owner $owner)
    {
        $owner->update($request->validated());

        return $this->success(OwnerResource::make($owner->load('center')));
    }

    public function destroy(OwnerRequest $request, SubscriptionBilling $billing)
    {
        $centerIds = Center::query()->whereIn('owner_id', $request->ids)->pluck('id');

        $isDeleted = DB::transaction(function () use ($request, $billing, $centerIds) {
            $subscriptions = CenterSubscription::query()->whereIn('center_id', $centerIds)->orderBy('id')->lockForUpdate()->get();

            if (!$subscriptions->every(fn (CenterSubscription $subscription) => $subscription->isDeletable())) {
                return false;
            }

            $subscriptions->each(fn (CenterSubscription $subscription) => $billing->stopBilling($subscription));

            Owner::query()
                ->whereIn('id', $request->ids)
                ->get()
                ->each(fn (Owner $owner) => $owner->delete());

            return true;
        });

        return $isDeleted ? $this->success() : $this->failed(CenterSubscription::OWNER_NOT_DELETABLE_MESSAGE);
    }
}
