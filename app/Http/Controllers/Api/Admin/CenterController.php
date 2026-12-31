<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\AdminRole;
use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterRequest;
use App\Http\Resources\CenterContractResource;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Owner;
use App\Services\SubscriptionBilling;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// 센터 관리. 센터는 대표 가입으로만 생겨 등록이 없다
class CenterController extends ApiController
{
    const HAS_PEOPLE_MESSAGE = '회원이나 트레이너가 있는 센터는 삭제할 수 없습니다.';

    // 센터 표가 아니라 구독(CenterSubscription)에 저장하는 칸
    const SUBSCRIPTION_FIELDS = ['monthly_price', 'is_exempt'];

    public function index(CenterRequest $request)
    {
        $query = Center::query()
            ->with('subscription.latestPayment')
            ->when($request->filled('subscription_status'), function (Builder $query) use ($request) {
                $query->whereHas('subscription', fn (Builder $subscriptionQuery) => $subscriptionQuery->whereStatusFilter($request->subscription_status));
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                // 가입 코드를 보지 못하는 관리자는 이름으로만 찾는다 (CenterResource 의 code 조건과 같다)
                $canSeeCode = auth()->user()->hasRole(AdminRole::SUPER, AdminRole::GENERAL);

                $query->where(function (Builder $wordQuery) use ($request, $canSeeCode) {
                    $wordQuery->where('name', 'like', '%' . $request->word . '%')
                        ->when($canSeeCode, fn (Builder $codeQuery) => $codeQuery->orWhere('code', 'like', '%' . $request->word . '%'));
                });
            })
            ->when($request->filled('started_at'), function (Builder $query) use ($request) {
                $query->where('created_at', '>=', $request->started_at);
            })
            ->when($request->filled('ended_at'), function (Builder $query) use ($request) {
                $query->where('created_at', '<=', $request->ended_at . ' 23:59:59');
            });

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (CenterRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return CenterResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Center $center)
    {
        return $this->respondCenter($center);
    }

    /** 센터 정보 수정. 가입 코드는 대표 로그인 식별자라 받지 않는다. 비콘 UUID 와 번호는 대표도 설정에서 넣는다 (Owner\BeaconController, 정해야할것 04-G)
     * 프로티에 내는 월 이용요금과 결제 없이 이용도 여기서 바꾼다 (고객 답 12-14). 이용요금을 바꿀 수 없으면 센터 정보도 저장하지 않는다
     */
    public function update(CenterRequest $request, Center $center, SubscriptionBilling $billing)
    {
        $data = $request->validated();

        // 비콘 UUID 는 기기마다 대소문자가 달라 대문자로 맞춰 저장한다
        if (array_key_exists('beacon_uuid', $data) && $data['beacon_uuid'] !== null) {
            $data['beacon_uuid'] = Str::upper($data['beacon_uuid']);
        }

        // 보내지 않은 칸은 저장된 값으로 본다. 지운 센터의 비콘까지 본다 (센터를 지울 때 비콘을 비운다)
        $beaconUuid = array_key_exists('beacon_uuid', $data) ? $data['beacon_uuid'] : $center->beacon_uuid;
        $beaconMajor = array_key_exists('beacon_major', $data) ? $data['beacon_major'] : $center->beacon_major;

        // 비콘 번호는 그 UUID 안에서 센터를 나누는 값이라 UUID 없이 둘 수 없다
        if ($beaconMajor !== null && $beaconUuid === null) {
            return $this->failed('비콘 번호는 비콘 UUID 와 같이 넣어주세요.');
        }

        if (Center::isBeaconTaken($beaconUuid, $beaconMajor, $center->id)) {
            return $this->failed('다른 센터가 쓰고 있는 비콘입니다.');
        }

        // 트랜잭션의 첫 조회가 구독 행을 잠그는 조회여야 기다리는 사이 시작된 결제를 본다. 그래서 구독은 트랜잭션 밖에서 읽는다 (SubscriptionBilling)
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

    /** 지점의 이용요금 계약 조건. 등록한 조건이 없으면 data 가 null 이다
     */
    public function contract(Center $center)
    {
        return $this->respondContract($center->subscription);
    }

    /** 계약 조건 등록, 변경. 조건이 바뀌면 대표의 동의를 다시 받는다
     */
    public function saveContract(CenterRequest $request, Center $center, SubscriptionBilling $billing)
    {
        $subscription = $center->subscription;
        $rejectedMessage = $billing->registerContract($subscription, $request->validated(), auth()->id());

        return $rejectedMessage === null ? $this->respondContract($subscription) : $this->failed($rejectedMessage);
    }

    /** 계약 조건 취소
     */
    public function deleteContract(Center $center, SubscriptionBilling $billing)
    {
        $billing->cancelContract($center->subscription);

        return $this->success();
    }

    // 합의가 필요한데 아직 표시하지 않은 지점 (대시보드)
    public function pendingProcessingAgreements()
    {
        return $this->success(Center::query()
            ->where('processing_agreement_required', true)
            ->whereNull('processing_agreed_at')
            ->orderBy('id')
            ->get(['id', 'name']));
    }

    public function processingAgreement(Center $center)
    {
        return $this->respondProcessingAgreement($center);
    }

    public function saveProcessingAgreement(Request $request, Center $center)
    {
        $request->validate(['agreed' => ['required', 'boolean']]);
        $center->update(['processing_agreed_at' => $request->boolean('agreed') ? ($center->processing_agreed_at ?? now()->toDateTimeString()) : null]);

        return $this->respondProcessingAgreement($center);
    }

    private function respondProcessingAgreement(Center $center)
    {
        return $this->success([
            'processing_agreement_required' => (bool) $center->processing_agreement_required,
            'processing_agreed_at' => $center->processing_agreed_at === null ? null : Carbon::parse($center->processing_agreed_at)->toDateTimeString(),
        ]);
    }

    private function respondContract(CenterSubscription $subscription)
    {
        $contract = $subscription->contract()->first();

        return $this->success($contract === null ? null : CenterContractResource::make($contract));
    }

    /** 이메일이나 전화로 받은 해지 신청 접수 (이용약관 제9조 1항). 대표가 대표 웹에서 신청한 해지와 같고, 결제 없이 이용하는 센터는 접수한 날 이용이 끝난다
     */
    public function cancelSubscription(Center $center, SubscriptionBilling $billing)
    {
        $rejectedMessage = $billing->cancel($center->subscription, true);

        return $rejectedMessage === null ? $this->respondCenter($center) : $this->failed($rejectedMessage);
    }

    /** 센터 일괄 삭제 (soft delete). 회원 명부나 퇴사가 아닌 소속이 있는 센터(정해야할것 02-J), 이용요금을 결제하고 있는 센터가 하나라도 있으면 하나도 지우지 않는다
     */
    public function destroy(CenterRequest $request, SubscriptionBilling $billing)
    {
        $rejectedMessage = DB::transaction(function () use ($request, $billing) {
            // 이용요금 결제와 센터 수정이 구독 행을 먼저 잡아서 같은 순서로 잡는다
            $subscriptions = CenterSubscription::query()->whereIn('center_id', $request->ids)->orderBy('id')->lockForUpdate()->get();

            /*
             * 센터 행을 잡은 뒤 확인한다. 회원 센터 고르기와 트레이너 근무 센터 추가도 센터 행을 잡고 만들어,
             * 확인과 삭제 사이에 명부 행이나 소속이 생기지 않는다
             */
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
                // 지운 센터의 비콘을 다른 센터에 다시 줄 수 있게 비운다 (비콘 겹침 확인은 지운 센터도 본다)
                $center->update(['beacon_uuid' => null, 'beacon_major' => null]);
                $center->delete();
            });

            // 지운 센터를 지금 센터로 둔 대표는 남은 지점 중 가장 먼저 가입한 지점으로, 없으면 비운다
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

    // 센터 패널의 값 (대표, 시설, 이용요금 구독)
    private function respondCenter(Center $center)
    {
        return $this->success(CenterResource::make($center->refresh()->load(['owner', 'facilities', 'subscription.latestPayment'])));
    }
}
