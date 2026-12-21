<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Owner;
use App\Services\SubscriptionBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CenterController extends ApiController
{
    const HAS_PEOPLE_MESSAGE = '회원이나 트레이너가 있는 센터는 삭제할 수 없습니다.';

    const SUBSCRIPTION_FIELDS = ['monthly_price', 'is_exempt'];

    public function index(CenterRequest $request)
    {
        $query = Center::query()
            ->with('subscription.latestPayment')
            ->when($request->filled('subscription_status'), function (Builder $query) use ($request) {
                $query->whereHas('subscription', fn (Builder $subscriptionQuery) => $subscriptionQuery->whereStatusFilter($request->subscription_status));
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(function (Builder $wordQuery) use ($request) {
                    $wordQuery->where('name', 'like', '%' . $request->word . '%')
                        ->orWhere('code', 'like', '%' . $request->word . '%');
                });
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('created_at', '>=', $request->started_at);
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('created_at', '<=', $request->ended_at . ' 23:59:59');
            });

        $this->sortByRequest($query, $request);

        return CenterResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Center $center)
    {
        return $this->respondCenter($center);
    }

    public function update(CenterRequest $request, Center $center, SubscriptionBilling $billing)
    {
        $data = $request->validated();

        if (array_key_exists('beacon_uuid', $data) && $data['beacon_uuid'] !== null) {
            $data['beacon_uuid'] = Str::upper($data['beacon_uuid']);
        }

        $beaconUuid = array_key_exists('beacon_uuid', $data) ? $data['beacon_uuid'] : $center->beacon_uuid;
        $beaconMajor = array_key_exists('beacon_major', $data) ? $data['beacon_major'] : $center->beacon_major;

        if ($beaconMajor !== null && $beaconUuid === null) {
            return $this->failed('비콘 번호는 비콘 UUID 와 같이 넣어주세요.');
        }

        if (Center::isBeaconTaken($beaconUuid, $beaconMajor, $center->id)) {
            return $this->failed('다른 센터가 쓰고 있는 비콘입니다.');
        }

        $subscription = $center->subscription;

        $rejectedMessage = DB::transaction(function () use ($center, $subscription, $billing, $data) {
            $rejectedMessage = $billing->updateTerms($subscription, Arr::only($data, self::SUBSCRIPTION_FIELDS));

            if ($rejectedMessage === null) {
                $center->update(Arr::except($data, self::SUBSCRIPTION_FIELDS));
            }

            return $rejectedMessage;
        });

        return $rejectedMessage === null ? $this->respondCenter($center) : $this->failed($rejectedMessage);
    }

    public function cancelSubscription(Center $center, SubscriptionBilling $billing)
    {
        $rejectedMessage = $billing->cancel($center->subscription, true);

        return $rejectedMessage === null ? $this->respondCenter($center) : $this->failed($rejectedMessage);
    }

    public function destroy(CenterRequest $request, SubscriptionBilling $billing)
    {
        $rejectedMessage = DB::transaction(function () use ($request, $billing) {
            $subscriptions = CenterSubscription::query()->whereIn('center_id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            $centers = Center::query()->whereIn('id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            $hasPeople = CenterUser::query()->whereIn('center_id', $centers->pluck('id'))->exists()
                || CenterTrainer::query()->whereIn('center_id', $centers->pluck('id'))->where('status', '!=', CenterTrainerStatus::RESIGNED)->exists();

            if ($hasPeople) {
                return self::HAS_PEOPLE_MESSAGE;
            }

            if (!$subscriptions->every(fn (CenterSubscription $subscription) => $subscription->isDeletable())) {
                return CenterSubscription::CENTER_NOT_DELETABLE_MESSAGE;
            }

            $subscriptions->each(fn (CenterSubscription $subscription) => $billing->stopBilling($subscription));

            $centers->each(function (Center $center) {
                $center->update(['beacon_uuid' => null, 'beacon_major' => null]);
                $center->delete();
            });

            Owner::query()
                ->whereIn('center_id', $centers->pluck('id'))
                ->whereIn('id', $centers->pluck('owner_id'))
                ->get()
                ->each(fn (Owner $owner) => $owner->update([
                    'center_id' => Center::query()->where('owner_id', $owner->id)->min('id'),
                ]));

            return null;
        });

        return $rejectedMessage === null ? $this->success() : $this->failed($rejectedMessage);
    }

    private function respondCenter(Center $center)
    {
        return $this->success(CenterResource::make($center->refresh()->load(['owner', 'facilities', 'subscription.latestPayment'])));
    }
}
