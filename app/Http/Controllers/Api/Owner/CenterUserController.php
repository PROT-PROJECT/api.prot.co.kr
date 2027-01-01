<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Enums\PtProductType;
use App\Enums\TrainerUserSource;
use App\Enums\UserStatus;
use App\Exceptions\SmsException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterUserRequest;
use App\Http\Resources\CenterUserResource;
use App\Http\Resources\PaymentResource;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\MembershipPause;
use App\Models\MembershipProduct;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Services\Notifier;
use App\Services\Sms;
use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class CenterUserController extends ApiController
{
    const NOT_MY_CENTER_USER_MESSAGE = '자기 센터 회원만 관리할 수 있습니다.';

    const NOT_CENTER_PRODUCT_MESSAGE = '헬스장 상품을 찾을 수 없습니다.';

    const NOT_ACTIVE_TRAINER_MESSAGE = '활동중인 소속 트레이너만 고를 수 있습니다.';

    const LINK_REQUEST_MESSAGE = "[PROT] %s에서 PROT 앱 연동을 요청했어요. 앱을 설치하고 이 휴대폰 번호로 가입하신 뒤 %s(을)를 선택하시면 회원 정보가 연동됩니다.\n앱 설치: %s";

    const APP_INSTALL_PATH = '/install?center=%d';

    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUserQuery = fn () => CenterUser::query()->where('center_id', $center->id);

        $normalTicket = fn (Builder $ptTicketQuery) => $ptTicketQuery->where('type', PtProductType::NORMAL);
        $endedNormalQuery = $centerUserQuery()->whereHas('ptTickets', fn (Builder $ptTicketQuery) => $normalTicket($ptTicketQuery)->ended());
        $endedNormalCount = $endedNormalQuery->clone()->count();
        $reRegisteredCount = $endedNormalQuery->clone()->whereHas('ptTickets', $normalTicket, '>=', 2)->count();

        return $this->success([
            'total_count' => $centerUserQuery()->count(),
            'joined_this_month_count' => $centerUserQuery()->whereBetween('joined_on', [today()->startOfMonth()->toDateString(), today()->toDateString()])->count(),
            'pt_active_count' => $centerUserQuery()->whereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->alive())->count(),
            're_registration_rate' => $endedNormalCount === 0 ? null : (int) round($reRegisteredCount / $endedNormalCount * 100),
            'status_counts' => collect(UserStatus::getOwnerValues())
                ->mapWithKeys(fn (string $status) => [$status => $centerUserQuery()->whereUserStatus($status)->count()]),
        ]);
    }

    public function index(CenterUserRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $centerUsers = CenterUser::query()
            ->withBoardValues()
            ->where('center_id', $center->id)
            ->when($request->filled('word'), fn (Builder $wordQuery) => $wordQuery->where('name', 'like', '%' . $request->word . '%'))
            ->when($request->filled('status'), fn (Builder $statusQuery) => $statusQuery->whereUserStatus($request->status))
            ->orderByDesc('joined_on')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return CenterUserResource::collection($centerUsers);
    }

    public function store(CenterUserRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($request->filled('trainer_id') && !$request->filled('pt_product_id')) {
            return $this->failed('담당 트레이너는 PT 종류와 같이 골라 주세요.');
        }

        $products = $this->findProducts($request, $center);

        if (is_string($products)) {
            return $this->failed($products);
        }

        [$membershipProduct, $ptProduct] = $products;
        $paymentRejectedMessage = $this->getPaymentRejectedMessage($request, $membershipProduct, $ptProduct);

        if ($paymentRejectedMessage) {
            return $this->failed($paymentRejectedMessage);
        }

        $result = DB::transaction(function () use ($request, $center, $membershipProduct, $ptProduct) {
            $trainer = $ptProduct ? $this->lockTrainer((int) ($request->trainer_id ?? $ptProduct->trainer_id)) : null;
            $trainerRejectedMessage = $ptProduct ? $this->getTrainerRejectedMessage($center, $trainer, $ptProduct) : null;

            if ($trainerRejectedMessage) {
                return $trainerRejectedMessage;
            }

            CenterUser::lockSameContact($center->id, $request->contact);

            $locked = Center::query()->whereKey($center->id)->lockForUpdate()->first();

            if (!$locked) {
                return Center::NOT_SELECTED_MESSAGE;
            }

            if (!$locked->canRegisterMembers()) {
                return Center::PROCESSING_AGREEMENT_MESSAGE;
            }

            if (CenterUser::findSameContactLocked($center->id, $request->contact)->isNotEmpty()) {
                return CenterUser::DUPLICATE_CONTACT_MESSAGE;
            }

            $centerUser = CenterUser::query()->create([
                'center_id' => $center->id,
                'user_id' => null,
                'name' => $request->name,
                'contact' => $request->contact,
                'email' => $request->email,
                'joined_on' => $request->joined_on ?? today()->toDateString(),
                'linked_at' => null,
            ]);

            $this->register($centerUser, $request, $membershipProduct, $ptProduct, $trainer);

            return $centerUser;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterUserResource::make($this->findBoardRow($result->id)));
    }

    /** 현장 결제 등록: 회원에게 PT 상품을 팔아 이용권과 결제를 만든다. 판매 담당자를 결제에 남긴다
     */
    public function sellPt(CenterUserRequest $request, CenterUser $centerUser)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($centerUser->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_USER_MESSAGE);
        }

        $ptProduct = PtProduct::query()->where('center_id', $center->id)->find($request->pt_product_id);

        if (!$ptProduct) {
            return $this->failed(self::NOT_CENTER_PRODUCT_MESSAGE);
        }

        if ((int) $ptProduct->price === 0) {
            return $this->failed('0원 상품은 결제를 등록하지 않습니다.');
        }

        $installmentRejectedMessage = Payment::getInstallmentRejectedMessage($request->input('method'), (int) $request->installment_months);

        if ($installmentRejectedMessage) {
            return $this->failed($installmentRejectedMessage);
        }

        $result = DB::transaction(function () use ($request, $center, $centerUser, $ptProduct) {
            // 잠그는 순서는 update() 와 같다 (트레이너, 명부 행)
            $trainer = $this->lockTrainer((int) $ptProduct->trainer_id);
            $seller = $this->lockTrainer((int) $request->seller_trainer_id);
            $rejectedMessage = $this->getTrainerRejectedMessage($center, $trainer, $ptProduct)
                ?? $this->getUnavailableTrainerMessage($center, $seller);

            if ($rejectedMessage) {
                return $rejectedMessage;
            }

            $centerUser = CenterUser::query()->lockForUpdate()->find($centerUser->id);

            if (!$centerUser) {
                return self::NOT_MY_CENTER_USER_MESSAGE;
            }

            $payment = $this->register($centerUser, $request, null, $ptProduct, $trainer);
            $payment->update(['seller_trainer_id' => $seller->id]);

            return $payment;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PaymentResource::make($result->refresh()->load(['centerUser', 'trainer', 'ptBooking'])));
    }

    public function update(CenterUserRequest $request, CenterUser $centerUser)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($centerUser->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_USER_MESSAGE);
        }

        $products = $this->findProducts($request, $center);

        if (is_string($products)) {
            return $this->failed($products);
        }

        [$membershipProduct, $ptProduct] = $products;
        $paymentRejectedMessage = $this->getPaymentRejectedMessage($request, $membershipProduct, $ptProduct);

        if ($paymentRejectedMessage) {
            return $this->failed($paymentRejectedMessage);
        }

        $isTrainerChange = $request->filled('trainer_id') && !$ptProduct;

        $result = DB::transaction(function () use ($request, $center, $centerUser, $membershipProduct, $ptProduct, $isTrainerChange) {
            $trainer = $request->filled('trainer_id') || $ptProduct ? $this->lockTrainer((int) ($request->trainer_id ?? $ptProduct->trainer_id)) : null;
            $centerUser = CenterUser::query()->lockForUpdate()->find($centerUser->id);

            if (!$centerUser) {
                return self::NOT_MY_CENTER_USER_MESSAGE;
            }

            $contact = StringUtils::extractNumber($request->contact);
            $isContactChanged = $contact !== $centerUser->contact;

            if ($isContactChanged && $centerUser->user_id !== null) {
                return '앱과 연동된 회원의 연락처는 바꿀 수 없습니다.';
            }

            if ($isContactChanged) {
                CenterUser::lockSameContact($center->id, $contact);
            }

            $currentPtTicket = $isTrainerChange ? $this->lockCurrentPtTicket($centerUser) : null;

            if ($isContactChanged) {
                Center::query()->whereKey($center->id)->lockForUpdate()->first();

                if (CenterUser::findSameContactLocked($center->id, $contact)->contains(fn (CenterUser $sameContact) => $sameContact->id !== $centerUser->id)) {
                    return CenterUser::DUPLICATE_CONTACT_MESSAGE;
                }
            }

            if ($ptProduct) {
                $trainerRejectedMessage = $this->getTrainerRejectedMessage($center, $trainer, $ptProduct);

                if ($trainerRejectedMessage) {
                    return $trainerRejectedMessage;
                }

                if ($ptProduct->type === PtProductType::TRIAL && $centerUser->hasTrialTicket()) {
                    return '무료 체험은 한 번만 등록할 수 있습니다.';
                }
            }

            $isTrainerChanged = false;

            if ($isTrainerChange) {
                if (!$currentPtTicket) {
                    return '담당 트레이너를 바꿀 PT 이용권이 없습니다.';
                }

                $isTrainerChanged = $currentPtTicket->trainer_id !== $trainer?->id;
                $trainerChangeRejectedMessage = $isTrainerChanged ? $this->getTrainerChangeRejectedMessage($center, $trainer, $currentPtTicket) : null;

                if ($trainerChangeRejectedMessage) {
                    return $trainerChangeRejectedMessage;
                }
            }

            $centerUser->update([
                'name' => $request->name,
                'contact' => $contact,
                'email' => $request->email,
                'joined_on' => $request->joined_on ?? $centerUser->joined_on,
                // 연락처를 바꾼 명부는 이름이 같은 계정에만 잇는다 (CenterUser::isNameMismatch)
                ...($isContactChanged ? ['contact_changed_at' => now()->toDateTimeString()] : []),
            ]);

            $this->register($centerUser, $request, $membershipProduct, $ptProduct, $trainer);

            if ($isTrainerChanged) {
                // 코드로 등록했던 예전 담당의 연결이 이용권이 옮겨 간 뒤에도 담당 중으로 세어지지 않게 한다
                TrainerUser::query()
                    ->where('trainer_id', $currentPtTicket->trainer_id)
                    ->where('center_user_id', $centerUser->id)
                    ->update(['source' => TrainerUserSource::TICKET]);
                $currentPtTicket->update(['trainer_id' => $trainer->id]);
                $this->assignTrainer($trainer, $centerUser);
            }

            return $centerUser;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterUserResource::make($this->findBoardRow($result->id)));
    }

    public function destroy(CenterUser $centerUser)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($centerUser->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_USER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerUser) {
            $centerUser = CenterUser::query()->lockForUpdate()->find($centerUser->id);

            if (!$centerUser) {
                return null;
            }

            if ($centerUser->hasUnfinishedLesson()) {
                return CenterUser::UNFINISHED_LESSON_MESSAGE;
            }

            $centerUser->delete();

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }

    public function requestLink(CenterUserRequest $request, Sms $sms)
    {
        $center = $this->getCurrentCenterOrFail();
        $ids = collect($request->ids)->map(fn ($id) => (int) $id)->unique();

        $centerUsers = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereKey($ids->all())
            ->orderBy('id')
            ->get();

        if ($centerUsers->count() !== $ids->count()) {
            return $this->failed('자기 센터 회원만 고를 수 있습니다.');
        }

        // 합의 대기 지점은 회원이 문자를 받아도 연결할 수 없으니 보내지 않는다 (24시간 제한도 기록하지 않는다)
        if (!$center->canRegisterMembers()) {
            return $this->failed(Center::PROCESSING_AGREEMENT_MESSAGE);
        }

        $linkRequestedCenterUsers = $centerUsers
            ->filter(fn (CenterUser $centerUser) => $centerUser->user_id === null)
            ->filter(fn (CenterUser $centerUser) => Cache::add(CenterUser::getLinkRequestKey($centerUser->id), true, CenterUser::LINK_REQUEST_DECAY_SECONDS))
            ->values();

        if ($linkRequestedCenterUsers->isEmpty()) {
            return $this->failed('연동 요청을 보낼 회원이 없습니다.');
        }

        $message = StringUtils::resolveJosa(sprintf(self::LINK_REQUEST_MESSAGE, $center->name, $center->name, config('app.client_url') . sprintf(self::APP_INSTALL_PATH, $center->id)));

        try {
            $sms->send($linkRequestedCenterUsers->pluck('contact')->all(), $message);
        } catch (Throwable $exception) {
            $linkRequestedCenterUsers->each(fn (CenterUser $centerUser) => Cache::forget(CenterUser::getLinkRequestKey($centerUser->id)));

            if ($exception instanceof SmsException) {
                return $this->failed($exception->getMessage());
            }

            throw $exception;
        }

        return $this->success(['sent_count' => $linkRequestedCenterUsers->count()]);
    }

    private function findProducts(CenterUserRequest $request, Center $center): array|string
    {
        $membershipProduct = $request->filled('membership_product_id')
            ? MembershipProduct::query()->where('center_id', $center->id)->find($request->membership_product_id)
            : null;
        $ptProduct = $request->filled('pt_product_id')
            ? PtProduct::query()->where('center_id', $center->id)->find($request->pt_product_id)
            : null;

        if (($request->filled('membership_product_id') && !$membershipProduct) || ($request->filled('pt_product_id') && !$ptProduct)) {
            return self::NOT_CENTER_PRODUCT_MESSAGE;
        }

        return [$membershipProduct, $ptProduct];
    }

    private function getPaymentRejectedMessage(CenterUserRequest $request, ?MembershipProduct $membershipProduct, ?PtProduct $ptProduct): ?string
    {
        $hasPaidProduct = collect([$membershipProduct, $ptProduct])->filter()->contains(fn ($product) => $product->price > 0);

        if ($hasPaidProduct && !$request->filled('method')) {
            return '결제 방식을 골라 주세요.';
        }

        return Payment::getInstallmentRejectedMessage($request->input('method'), (int) $request->installment_months);
    }

    private function lockTrainer(int $trainerId): ?Trainer
    {
        return Trainer::withTrashed()->sharedLock()->find($trainerId);
    }

    private function getTrainerRejectedMessage(Center $center, ?Trainer $trainer, PtProduct $ptProduct): ?string
    {
        $rejectedMessage = $this->getUnavailableTrainerMessage($center, $trainer);

        if ($rejectedMessage) {
            return $rejectedMessage;
        }

        if ($trainer->id !== $ptProduct->trainer_id) {
            return '이 상품의 담당 트레이너와 다릅니다.';
        }

        return null;
    }

    private function getUnavailableTrainerMessage(Center $center, ?Trainer $trainer): ?string
    {
        if ($trainer === null || $trainer->trashed() || !CenterTrainer::query()->whereActive($center->id, $trainer->id)->exists()) {
            return self::NOT_ACTIVE_TRAINER_MESSAGE;
        }

        return $trainer->isSuspended() ? Trainer::SUSPENDED_TRAINER_MESSAGE : null;
    }

    private function lockCurrentPtTicket(CenterUser $centerUser): ?PtTicket
    {
        $currentPtTicketId = $centerUser->currentPtTicket()->value('pt_tickets.id');
        $ptTicket = $currentPtTicketId === null ? null : PtTicket::query()->lockForUpdate()->find($currentPtTicketId);

        $isAlive = $ptTicket !== null
            && $ptTicket->refunded_at === null
            && $ptTicket->coversDate(today()->toDateString())
            && $ptTicket->getRemainingCount() > 0;

        return $isAlive ? $ptTicket : null;
    }

    private function getTrainerChangeRejectedMessage(Center $center, ?Trainer $trainer, PtTicket $ptTicket): ?string
    {
        $rejectedMessage = $this->getUnavailableTrainerMessage($center, $trainer);

        if ($rejectedMessage) {
            return $rejectedMessage;
        }

        if (Lesson::query()->where('pt_ticket_id', $ptTicket->id)->unfinished()->exists()) {
            return '예정된 수업이 있어 담당 트레이너를 바꿀 수 없습니다.';
        }

        if (PtBooking::query()->where('pt_ticket_id', $ptTicket->id)->whereAwaiting()->exists()) {
            return '대기 중인 예약 신청이 있어 담당 트레이너를 바꿀 수 없습니다.';
        }

        return null;
    }

    private function register(CenterUser $centerUser, CenterUserRequest $request, ?MembershipProduct $membershipProduct, ?PtProduct $ptProduct, ?Trainer $trainer): ?Payment
    {
        $ptPayment = null;

        $method = $request->input('method');
        $installmentMonths = (int) ($request->installment_months ?? 0);

        if ($membershipProduct) {
            $startedOn = Membership::getNextStartedOn($centerUser->id);

            $membership = Membership::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'membership_product_id' => $membershipProduct->id,
                'name' => $membershipProduct->name,
                'months' => $membershipProduct->months,
                'price' => $membershipProduct->price,
                'started_on' => $startedOn->toDateString(),
                'ended_on' => $startedOn->copy()->addMonthsNoOverflow($membershipProduct->months)->subDay()->toDateString(),
            ]);

            Payment::createPaid($membership, (string) $method, $installmentMonths);
        }

        if ($ptProduct) {
            $ptTicket = PtTicket::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'trainer_id' => $trainer->id,
                'pt_product_id' => $ptProduct->id,
                'name' => $ptProduct->name,
                'type' => $ptProduct->type,
                'lesson_count' => $ptProduct->lesson_count,
                'lesson_minutes' => $ptProduct->lesson_minutes,
                'price' => $ptProduct->price,
                'started_on' => today()->toDateString(),
                'expired_on' => PtTicket::getExpiredOn(today(), $ptProduct->valid_days, (int) $ptProduct->valid_months),
            ]);

            MembershipPause::stopNewTicket($ptTicket);
            $ptPayment = Payment::createPaid($ptTicket, (string) $method, $installmentMonths);
            $this->assignTrainer($trainer, $centerUser);
        }

        return $ptPayment;
    }

    private function assignTrainer(Trainer $trainer, CenterUser $centerUser): void
    {
        $trainerUser = TrainerUser::query()->firstOrCreate(
            ['trainer_id' => $trainer->id, 'center_user_id' => $centerUser->id],
            ['source' => TrainerUserSource::TICKET],
        );

        if ($trainerUser->wasRecentlyCreated) {
            Notifier::send([$trainer], NotificationType::USER_ASSIGNED, $centerUser->name, '담당 회원으로 등록됐어요', $trainerUser);
        }
    }

    private function findBoardRow(int $centerUserId): CenterUser
    {
        return CenterUser::query()->withBoardValues()->findOrFail($centerUserId);
    }
}
