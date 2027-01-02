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

/*
 * 대표 웹 회원 관리: 숫자 카드와 상태 탭 인원, 회원 표, 회원 추가와 수정 모달(회원권, PT 이용권 등록과 현장 결제, 담당 트레이너 바꾸기), 삭제, 일괄 연동.
 * 지금 센터의 명부 행만 다룬다. 금액은 상품 가격으로 정하고 요청으로 받지 않는다 (00 공통 규칙 금액)
 */
class CenterUserController extends ApiController
{
    const NOT_MY_CENTER_USER_MESSAGE = '자기 센터 회원만 관리할 수 있습니다.';

    const NOT_CENTER_PRODUCT_MESSAGE = '헬스장 상품을 찾을 수 없습니다.';

    const NOT_ACTIVE_TRAINER_MESSAGE = '활동중인 소속 트레이너만 고를 수 있습니다.';

    // 앱 설치 안내 문자. 끝에 회원앱 설치 안내 주소를 붙인다 (정해야할것 확정된 것 11-X)
    const LINK_REQUEST_MESSAGE = "[PROT] %s에서 PROT 앱 연동을 요청했어요. 앱을 설치하고 이 휴대폰 번호로 가입하신 뒤 %s(을)를 선택하시면 회원 정보가 연동됩니다.\n앱 설치: %s";

    const APP_INSTALL_PATH = '/install?center=%d';

    /** 숫자 카드 4개와 상태 탭 인원 (정해야할것 11-A). 트레이너 관리 화면의 PT 진행 중, 이탈 위험, 만료 임박 카드도 이 값을 쓴다
     */
    public function summary()
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUserQuery = fn () => CenterUser::query()->where('center_id', $center->id);

        // 재등록률: 끝난 NORMAL 이용권이 있는 회원 가운데 NORMAL 이용권을 두 개 이상 가진 회원의 비율. 무료 체험은 분모, 분자 모두에서 뺀다
        $normalTicket = fn (Builder $ptTicketQuery) => $ptTicketQuery->where('type', PtProductType::NORMAL);
        $endedNormalQuery = $centerUserQuery()->whereHas('ptTickets', fn (Builder $ptTicketQuery) => $normalTicket($ptTicketQuery)->ended());
        $endedNormalCount = $endedNormalQuery->clone()->count();
        $reRegisteredCount = $endedNormalQuery->clone()->whereHas('ptTickets', $normalTicket, '>=', 2)->count();

        return $this->success([
            'total_count' => $centerUserQuery()->count(),
            'joined_this_month_count' => $centerUserQuery()->whereBetween('joined_on', [today()->startOfMonth()->toDateString(), today()->toDateString()])->count(),
            'pt_active_count' => $centerUserQuery()->whereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->alive())->count(),
            're_registration_rate' => $endedNormalCount === 0 ? null : (int) round($reRegisteredCount / $endedNormalCount * 100),
            // 이탈 위험 카드는 DORMANT, 만료 임박 카드는 EXPIRING 이다 (Figma 는 카드와 탭 숫자가 다르지만 같은 기준 하나로 센다)
            'status_counts' => collect(UserStatus::getOwnerValues())
                ->mapWithKeys(fn (string $status) => [$status => $centerUserQuery()->whereUserStatus($status)->count()]),
        ]);
    }

    /** 회원 표. 상태 탭, 이름 검색, 가입일 최근순. 회원권 칸, 담당 트레이너 칸, 방문 수, 연동필요(user_id 가 비었다)를 같이 준다
     */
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

    /** 회원 추가. 앱 계정과 이어지지 않은 명부 행(연동필요)이 생기고, 고른 회원권, PT 이용권을 등록하며 현장 결제를 남긴다
     */
    public function store(CenterUserRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        // 담당 트레이너만 바꾸는 것은 수정 모달에서 지금 PT 이용권에 한다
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
            // 잠그는 순서는 트레이너(공유 잠금), 같은 번호 명부 행, 센터다 (00 공통 규칙). 트레이너 행은 대표 퇴사 처리와 관리자 탈퇴 처리가 소속, 계정을 바꾸는 것과 줄을 세운다
            $trainer = $ptProduct ? $this->lockTrainer((int) ($request->trainer_id ?? $ptProduct->trainer_id)) : null;
            $trainerRejectedMessage = $ptProduct ? $this->getTrainerRejectedMessage($center, $trainer, $ptProduct) : null;

            if ($trainerRejectedMessage) {
                return $trainerRejectedMessage;
            }

            // 같은 번호 행을 만드는 요청(대표 회원 추가, 회원 센터 고르기)은 모두 센터 행을 잡고 만들어, 센터 행을 잡은 뒤 다시 읽으면 먼저 만든 행이 보인다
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

            // 대표가 추가한 회원은 앱 계정과 이어지지 않는다. 회원이 같은 번호로 가입해 이 센터를 고르면 이어진다 (01)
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
            /*
             * 잠그는 순서는 트레이너(공유 잠금), 명부 행, 같은 번호 명부 행, 이용권, 센터다 (00 공통 규칙).
             * 명부 행은 같은 회원의 두 등록(무료 체험 한 번, 회원권 시작일)과 예약 신청, 수락(명부 행을 잡고 수업을 만든다)을 줄 세운다
             */
            $trainer = $request->filled('trainer_id') || $ptProduct ? $this->lockTrainer((int) ($request->trainer_id ?? $ptProduct->trainer_id)) : null;
            $centerUser = CenterUser::query()->lockForUpdate()->find($centerUser->id);

            if (!$centerUser) {
                return self::NOT_MY_CENTER_USER_MESSAGE;
            }

            $contact = StringUtils::extractNumber($request->contact);
            $isContactChanged = $contact !== $centerUser->contact;

            // 회원 앱 계정과는 연락처로 이어지므로 이어진 회원의 연락처는 대표가 바꾸지 않는다 (정해야할것 11-Q). 이어졌는지는 행을 잡은 뒤 본다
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

                // 무료 체험은 명부 행마다 한 번이다. 지운 이용권도 센다 (정해야할것 00-14)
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
                // 수정 모달의 가입일 칸은 비어서 시작해 보냈을 때만 바꾼다
                'joined_on' => $request->joined_on ?? $centerUser->joined_on,
                // 연락처를 바꾼 명부는 이름이 같은 계정에만 잇는다 (CenterUser::isNameMismatch)
                ...($isContactChanged ? ['contact_changed_at' => now()->toDateTimeString()] : []),
            ]);

            $this->register($centerUser, $request, $membershipProduct, $ptProduct, $trainer);

            // 그 이용권의 지난 결제 트레이너는 바꾸지 않는다. 정산은 수업의 trainer_id 로 센다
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

    /** 회원 삭제 (soft delete). 회원권, 이용권, 결제, 트레이너 연결은 남는다 (결제 내역은 지운 명부 행 이름이 보인다)
     */
    public function destroy(CenterUser $centerUser)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($centerUser->center_id !== $center->id) {
            return $this->failed(self::NOT_MY_CENTER_USER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerUser) {
            // 예약 수락(명부 행을 잡고 수업을 만든다)과 줄을 서게 명부 행을 잡은 뒤 끝나지 않은 수업을 본다 (정해야할것 11-L)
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

    /** 일괄 연동 요청. 고른 행 가운데 앱과 이어지지 않은 행의 휴대폰으로 앱 설치 안내 문자를 보낸다 (정해야할것 00-11).
     * 같은 행은 24시간에 한 번만 보낸다 (정해야할것 11-M). 명부 행은 바뀌지 않는다
     */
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
            // 보내지 못했으니 24시간 제한을 풀어 바로 다시 보낼 수 있게 한다. 100명이 넘어 나눠 보내다 실패하면 앞서 보낸 행도 함께 풀린다
            // 발송 설정이 없는 오류(RuntimeException)도 풀고 그대로 던진다. 설정을 채운 뒤 바로 다시 보낼 수 있다
            $linkRequestedCenterUsers->each(fn (CenterUser $centerUser) => Cache::forget(CenterUser::getLinkRequestKey($centerUser->id)));

            if ($exception instanceof SmsException) {
                return $this->failed($exception->getMessage());
            }

            throw $exception;
        }

        return $this->success(['sent_count' => $linkRequestedCenterUsers->count()]);
    }

    // 고른 회원권, PT 상품 [회원권 상품, PT 상품]. 지금 센터의 지우지 않은 상품이어야 한다 (숨긴 상품은 고를 수 있다, 정해야할것 04-B). 아니면 거절 문구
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

    // 결제 방식, 할부를 받을 수 없는 이유. 0원 상품만 고르면 결제를 남기지 않아 결제 방식이 없어도 된다 (정해야할것 11-P)
    private function getPaymentRejectedMessage(CenterUserRequest $request, ?MembershipProduct $membershipProduct, ?PtProduct $ptProduct): ?string
    {
        $hasPaidProduct = collect([$membershipProduct, $ptProduct])->filter()->contains(fn ($product) => $product->price > 0);

        // Request 에 같은 이름의 속성(HTTP 메서드)이 있어 input 으로 읽는다
        if ($hasPaidProduct && !$request->filled('method')) {
            return '결제 방식을 골라 주세요.';
        }

        return Payment::getInstallmentRejectedMessage($request->input('method'), (int) $request->installment_months);
    }

    // 담당 트레이너 계정 행을 공유 잠금으로 잡고 다시 읽는다. 탈퇴한 계정도 읽어 거절 문구를 고른다
    private function lockTrainer(int $trainerId): ?Trainer
    {
        return Trainer::withTrashed()->sharedLock()->find($trainerId);
    }

    /*
     * PT 이용권 담당 트레이너로 고를 수 없는 이유. 지금 센터에 활동중(ACTIVE)으로 소속되고 탈퇴하지 않은 트레이너 계정이어야 하고, 상품의 담당 트레이너와 같아야 한다.
     * 관리자 탈퇴 처리는 계정 행만 지워 소속 행이 ACTIVE 로 남을 수 있어 계정의 deleted_at 을 따로 본다 (휴직을 막는 것은 10 대표 PT 상품과 다르다, 정해야할것 10-B8, 11-K)
     */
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

    // 이용이 정지된 트레이너는 회원이 예약할 수 없어 담당으로 받지 않는다 (CenterTrainer::isBookable)
    private function getUnavailableTrainerMessage(Center $center, ?Trainer $trainer): ?string
    {
        if ($trainer === null || $trainer->trashed() || !CenterTrainer::query()->whereActive($center->id, $trainer->id)->exists()) {
            return self::NOT_ACTIVE_TRAINER_MESSAGE;
        }

        return $trainer->isSuspended() ? Trainer::SUSPENDED_TRAINER_MESSAGE : null;
    }

    /*
     * 지금 PT 이용권(살아 있는 이용권 중 만료일이 가장 이른 것)을 잡고 다시 읽는다. 그 사이 환불했거나 기간, 횟수가 끝났으면 null 이다.
     * 잠그는 조회가 아니면 MySQL 에서 트랜잭션 처음 스냅샷을 읽어 그 사이의 환불을 놓친다
     */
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

    /*
     * 지금 PT 이용권의 담당 트레이너를 바꿀 수 없는 이유. 끝나지 않은 수업과 응답을 기다리는 예약 신청이 있으면 막는다.
     * 예약 신청은 신청한 트레이너가 그 이용권으로 수업을 만들어, 담당을 바꾼 뒤 수락하면 담당이 아닌 트레이너 수업이 생긴다 (설계에 없어 더한 거절)
     */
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

    /*
     * 담당 트레이너와 회원을 PT 이용권 경로(TICKET)로 잇는다. 이미 이어져 있으면(트레이너 코드로 이어졌거나 전에 담당이었으면) 그대로 둔다.
     * 새로 이어지면 그 트레이너 계정에 담당 회원 등록 알림을 보낸다 (15 USER_ASSIGNED). 회원과 트레이너는 id 가 겹쳐 계정 모델로 넘긴다
     */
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

    // 회원 표 한 행과 같은 값으로 다시 읽는다 (추가, 수정 응답)
    private function findBoardRow(int $centerUserId): CenterUser
    {
        return CenterUser::query()->withBoardValues()->findOrFail($centerUserId);
    }
}
