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

// 대표 계정 관리 (회원 계정은 UserController, 트레이너 계정은 TrainerController). 계정은 센터 가입으로만 생겨 등록이 없다
class OwnerController extends ApiController
{
    public function index(OwnerRequest $request)
    {
        $query = Owner::query()->with('center');

        // 지금 센터, 검색어(이름, 휴대폰, 이메일), 가입일, 정렬. 정렬 칸은 OwnerRequest 의 order_by 로 거른다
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

    // 탈퇴 처리 (soft delete). 대표는 탈퇴 사유와 계정 복구가 없다. 탈퇴한 대표는 헬스장 코드로 로그인할 수 없다
    // 이용요금을 결제하고 있는 센터가 있는 대표가 한 명이라도 있으면 아무도 탈퇴 처리하지 않는다. 로그인할 수 없는 대표의 카드로 계속 결제되지 않게 한다
    public function destroy(OwnerRequest $request, SubscriptionBilling $billing)
    {
        // 트랜잭션의 첫 조회가 구독 행을 잠그는 조회여야 기다리는 사이 시작된 결제를 본다. 그래서 센터는 트랜잭션 밖에서 읽는다 (SubscriptionBilling)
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
