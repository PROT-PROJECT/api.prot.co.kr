<?php

namespace App\Models;

use App\Enums\CenterTrainerStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Services\TossBilling;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/*
 * 센터가 프로티에 내는 월 이용요금의 구독 (고객 답 12-14, 설계서 17 이용요금.md). 센터마다 한 행이고 센터를 만들 때 같이 생긴다 (Center 생성 이벤트).
 * 월 금액이 있는 센터만 대표가 카드를 등록하고 결제한다. 새 센터는 기본 월 이용요금으로 만들고(createFor), 프로티가 관리자 웹에서 센터마다 바꾼다. 결제한 기간 동안 이용하고 첫 결제일과 같은 날짜에 매달 결제한다.
 * 결제, 실패, 종료, 해지, 금액 변경은 모두 App\Services\SubscriptionBilling 이 이 행을 잠그고 바꾼다. 이 모델은 값으로 정해지는 것만 답한다.
 * 회원이 센터에 내는 PT 결제(Payment)와는 다른 돈이다
 */
class CenterSubscription extends BaseModel
{
    // 이용 중인 센터의 금액은 이만큼 전에 알린 뒤 바꾼다 (이용약관 제8조 5항)
    const PRICE_NOTICE_DAYS = 30;

    const NOT_ENABLED_MESSAGE = '지금은 이용요금을 결제할 수 없습니다. 프로티에 문의해주세요.';

    const PRICE_REQUIRED_MESSAGE = '이용요금이 등록되지 않은 헬스장입니다. 프로티에 도입을 문의해주세요.';

    const NOT_MY_CENTER_MESSAGE = '내 헬스장의 카드만 등록할 수 있습니다.';

    const CARD_REQUIRED_MESSAGE = '결제할 카드를 먼저 등록해주세요.';

    const TERMS_REQUIRED_MESSAGE = '이용요금 결제 조건에 동의해주세요.';

    const TERMS_CHANGED_MESSAGE = '이용요금이나 결제일이 변경되었습니다. 결제 조건을 다시 확인해주세요.';

    const NOTHING_TO_PAY_MESSAGE = '결제할 이용요금이 없습니다.';

    const CARD_OF_CANCELED_MESSAGE = '해지를 신청한 헬스장은 카드를 변경할 수 없습니다. 해지를 취소한 뒤 변경해주세요.';

    const NOTHING_TO_CANCEL_MESSAGE = '해지할 정기결제가 없습니다.';

    const ALREADY_CANCELED_MESSAGE = '이미 해지를 신청한 헬스장입니다.';

    const CANCEL_NOT_UNDOABLE_MESSAGE = '이용 기간이 남은 해지 예정 헬스장만 해지를 취소할 수 있습니다.';

    const PRICE_NOT_EMPTIABLE_MESSAGE = '이용요금을 결제하고 있는 센터의 월 이용요금은 비울 수 없습니다.';

    const KEY_REQUIRED_MESSAGE = '이 서버에는 이용요금을 결제할 토스페이먼츠 키가 없어 변경할 수 없습니다.';

    const CENTER_NOT_DELETABLE_MESSAGE = '이용요금을 결제하고 있는 센터는 삭제할 수 없습니다. 해지를 접수하고 이용이 끝난 뒤 삭제해주세요.';

    const OWNER_NOT_DELETABLE_MESSAGE = '이용요금을 결제하고 있는 센터의 대표는 탈퇴 처리할 수 없습니다. 해지를 접수하고 이용이 끝난 뒤 처리해주세요.';

    // 관리자 센터 목록에서 결제 없이 이용하는 센터만 거르는 값. 이 센터들은 구독 상태(SubscriptionStatus)와 상관없이 이용해서 상태로 거를 때는 빠진다
    const EXEMPT_FILTER = 'exempt';

    // 토스페이먼츠의 답을 받지 못한 결제가 있는 동안 새 결제, 카드 변경, 해지, 금액 변경을 받지 않는다. 결제가 나중에 성공으로 확인돼 그 사이 바꾼 것이 사라지지 않게 한다
    const CONFIRMING_MESSAGE = '결제 결과를 확인하고 있습니다. 잠시 뒤 다시 시도해주세요.';

    const CONTRACT_BILLING_MESSAGE = '계약 조건을 적용하는 헬스장은 아직 화면에서 결제할 수 없습니다.';

    const CONTRACT_TERMS_MESSAGE = '계약 조건을 등록한 센터는 월 이용요금과 결제 없이 이용을 바꿀 수 없습니다. 계약 조건을 먼저 취소해주세요.';

    const CONTRACT_PAYING_MESSAGE = '이용요금을 결제하고 있는 센터는 계약 조건을 등록할 수 없습니다. 해지를 접수하고 이용이 끝난 뒤 등록해주세요.';

    const CONTRACT_ENDED_MESSAGE = '이용이 끝난 센터입니다. 결제 없이 이용으로 바꾼 뒤 계약 조건을 등록해주세요.';

    protected $guarded = ['id'];

    protected $casts = [
        'billing_key' => 'encrypted',
    ];

    protected $hidden = ['billing_key'];

    /*
     * 새 센터의 구독 행. 자동결제 키가 없는 서버에서는 이용요금을 결제할 수 없어 결제 없이 이용하는 센터로 만든다.
     * 그래서 프로티 명의 키를 받기 전의 서버는 지금처럼 동작하고, 나중에 키를 넣어도 쓰고 있던 센터가 갑자기 막히지 않는다
     * 키가 있는 서버의 센터는 기본 월 이용요금(config app.subscription_default_monthly_price)을 넣어 가입하자마자 결제할 수 있다 (사용자 지시 12-18)
     */
    public static function createFor(Center $center): static
    {
        $isBillingEnabled = TossBilling::isEnabled();

        return static::query()->create([
            'center_id' => $center->id,
            'monthly_price' => $isBillingEnabled ? config('app.subscription_default_monthly_price') : null,
            'is_exempt' => $isBillingEnabled ? 0 : 1,
            'status' => SubscriptionStatus::PENDING,
            'customer_key' => (string) Str::uuid(),
        ]);
    }

    /*
     * 이 센터를 지금 이용할 수 있는지 (Center::isUsable). 결제 없이 이용하는 센터, 이용 중, 다시 결제하는 중(결제 실패)이거나 해지 예정이고 결제한 기간이 남은 센터다.
     * 해지 예정은 날짜로도 봐서 이용 종료로 바꾸는 명령(subscriptions:end-canceled)이 늦어도 기간이 지나면 이용할 수 없다. whereUsable 과 같은 기준이다
     */
    public function isUsable(): bool
    {
        return $this->isExempt()
            || in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)
            || ($this->status === SubscriptionStatus::CANCEL_RESERVED && !$this->isPeriodEnded());
    }

    // 지금 이용할 수 있는 센터의 구독 (isUsable 과 같은 기준)
    public function scopeWhereUsable(Builder $query): void
    {
        $query->where(fn (Builder $usableQuery) => $usableQuery
            ->where($query->qualifyColumn('is_exempt'), 1)
            ->orWhereIn($query->qualifyColumn('status'), [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE])
            ->orWhere(fn (Builder $reservedQuery) => $reservedQuery
                ->where($query->qualifyColumn('status'), SubscriptionStatus::CANCEL_RESERVED)
                ->where($query->qualifyColumn('period_ended_on'), '>=', today()->toDateString())));
    }

    // 이 센터의 지금 계약 조건. 조건이 있는 센터는 결제하지 않는다 (CenterContract)
    public function contract()
    {
        return $this->hasOne(CenterContract::class, 'center_id', 'center_id')->whereNull('canceled_at');
    }

    public function hasContract(): bool
    {
        return $this->contract()->exists();
    }

    // 계약 조건을 등록할 수 없는 이유. 등록할 수 있으면 null 이다
    public function getContractRejectedMessage(): ?string
    {
        return match (true) {
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            $this->isPaying() => self::CONTRACT_PAYING_MESSAGE,
            $this->status === SubscriptionStatus::ENDED => self::CONTRACT_ENDED_MESSAGE,
            default => null,
        };
    }

    // 오늘 결제할 구독 (subscriptions:charge). 지운 센터, 결제 없이 이용하는 센터, 계약 조건이 있는 센터는 결제하지 않는다
    public function scopeWhereChargeable(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE])
            ->where($query->qualifyColumn('is_exempt'), 0)
            ->where($query->qualifyColumn('next_charge_on'), '<=', today()->toDateString())
            ->whereDoesntHave('contract')
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereNull($centerQuery->qualifyColumn('deleted_at')));
    }

    // 해지를 신청했고 결제한 기간이 지난 구독 (subscriptions:end-canceled)
    public function scopeWhereCancelExpired(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), SubscriptionStatus::CANCEL_RESERVED)
            ->where($query->qualifyColumn('period_ended_on'), '<', today()->toDateString());
    }

    public function isCancelExpired(): bool
    {
        return $this->status === SubscriptionStatus::CANCEL_RESERVED && $this->isPeriodEnded();
    }

    // 결제 없이 이용하는 센터인지
    public function isExempt(): bool
    {
        return (int) $this->is_exempt === 1;
    }

    // 매달 결제하고 있는 센터인지 (이용 중, 결제 실패, 해지 예정). 금액은 예약해서 바꾸고 센터나 대표를 삭제하지 못한다
    public function isPaying(): bool
    {
        return !$this->isExempt()
            && in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE, SubscriptionStatus::CANCEL_RESERVED], true);
    }

    // 센터나 그 대표 계정을 삭제할 수 있는지. 매달 결제하고 있거나 결제 결과를 확인하고 있으면 삭제하지 않는다 (로그인할 수 없는 대표의 카드로 계속 결제되지 않게)
    public function isDeletable(): bool
    {
        return !$this->isPaying() && !$this->hasConfirmingPayment();
    }

    // 관리자 센터 목록의 구독 상태 필터. $status 는 SubscriptionStatus 값이나 EXEMPT_FILTER 다
    public function scopeWhereStatusFilter(Builder $query, string $status): void
    {
        $query->where($query->qualifyColumn('is_exempt'), $status === self::EXEMPT_FILTER ? 1 : 0)
            ->when($status !== self::EXEMPT_FILTER, fn (Builder $statusQuery) => $statusQuery->where($statusQuery->qualifyColumn('status'), $status));
    }

    // 대표가 지금 화면에서 결제할 요금이 있는지 (첫 결제, 이용 종료 뒤 다시 결제, 밀린 요금)
    public function needsPayment(): bool
    {
        return in_array($this->status, [SubscriptionStatus::PENDING, SubscriptionStatus::PAST_DUE, SubscriptionStatus::ENDED], true);
    }

    // 다음 결제가 지금 이용 기간에 이어지는지 (정기결제, 밀린 요금). 아니면 첫 결제이거나 이용이 끝난 뒤 다시 하는 결제라 결제한 날부터 시작한다
    public function isRenewing(): bool
    {
        return in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true);
    }

    /*
     * 지금 결제하면 새로 정해지는 매월 결제일 (첫 결제, 이용 종료 뒤 다시 결제. 결제한 날과 같은 날짜). 매달 결제하고 있으면 결제일이 바뀌지 않아 null 이다.
     * 값이 있으면 결제할 때마다 대표가 그때의 금액과 이 결제일에 동의해야 한다 (getAgreementRejectedMessage)
     */
    public function getNewBillingDay(): ?int
    {
        return $this->needsPayment() && !$this->isRenewing() ? today()->day : null;
    }

    // 결제한 이용 기간이 지났는지
    public function isPeriodEnded(): bool
    {
        return $this->period_ended_on < today()->toDateString();
    }

    // 토스페이먼츠의 답을 받지 못해 결제됐는지 모르는 결제가 있는지
    public function hasConfirmingPayment(): bool
    {
        return $this->payments()->where('status', SubscriptionPaymentStatus::CONFIRMING)->exists();
    }

    // 대표가 지금 화면에서 결제할 수 없는 이유. 결제할 수 있으면 null 이다. $agreedTerms 는 getAgreementRejectedMessage 와 같다
    public function getPaymentRejectedMessage(?array $agreedTerms): ?string
    {
        return match (true) {
            $this->hasContract() => self::CONTRACT_BILLING_MESSAGE,
            !TossBilling::isEnabled() => self::NOT_ENABLED_MESSAGE,
            $this->monthly_price === null => self::PRICE_REQUIRED_MESSAGE,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            !$this->needsPayment() => self::NOTHING_TO_PAY_MESSAGE,
            $this->billing_key === null => self::CARD_REQUIRED_MESSAGE,
            default => $this->getAgreementRejectedMessage($agreedTerms),
        };
    }

    // 카드를 등록하거나 바꿀 수 없는 이유. 등록할 수 있으면 null 이다. 낼 요금이 있으면 이어서 결제하므로 결제 조건에 동의했는지도 본다
    public function getCardRejectedMessage(?array $agreedTerms): ?string
    {
        return match (true) {
            $this->hasContract() => self::CONTRACT_BILLING_MESSAGE,
            !TossBilling::isEnabled() => self::NOT_ENABLED_MESSAGE,
            $this->monthly_price === null => self::PRICE_REQUIRED_MESSAGE,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            $this->status === SubscriptionStatus::CANCEL_RESERVED => self::CARD_OF_CANCELED_MESSAGE,
            default => $this->getAgreementRejectedMessage($agreedTerms),
        };
    }

    /*
     * 첫 결제나 이용 종료 뒤 다시 하는 결제에 대표의 동의가 없거나, 동의한 뒤 금액이나 결제일이 바뀌었을 때의 거절 문구 (이용약관 제8조 3항).
     * 첫 결제가 거절되고 며칠 뒤 다시 결제하면 결제일이 달라지고 그 사이 프로티가 금액을 바꿨을 수도 있어, 앞에서 한 동의를 다시 쓰지 않는다.
     * 정기결제와 밀린 요금은 동의한 조건 그대로라 보지 않는다 (금액은 30일 전에 알리고 바꾼다)
     * $agreedTerms: 대표가 화면에서 보고 동의한 ['amount' => 매월 결제 금액(부가세 포함), 'billing_day' => 매월 결제일], 동의를 보내지 않았으면 null
     */
    private function getAgreementRejectedMessage(?array $agreedTerms): ?string
    {
        $newBillingDay = $this->getNewBillingDay();

        return match (true) {
            $newBillingDay === null => null,
            $agreedTerms === null => self::TERMS_REQUIRED_MESSAGE,
            $agreedTerms['amount'] !== SubscriptionPayment::getAmountsOf($this->monthly_price)['amount'], $agreedTerms['billing_day'] !== $newBillingDay => self::TERMS_CHANGED_MESSAGE,
            default => null,
        };
    }

    /*
     * 해지를 신청할 수 없는 이유. 신청할 수 있으면 null 이다.
     * 결제 없이 이용하는 센터는 해지할 결제가 없어 대표는 신청하지 못하고, 이메일이나 전화로 받은 해지를 프로티($isByAdmin)가 접수한다
     */
    public function getCancelRejectedMessage(bool $isByAdmin): ?string
    {
        return match (true) {
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            $this->status === SubscriptionStatus::CANCEL_RESERVED => self::ALREADY_CANCELED_MESSAGE,
            $this->isExempt() => $isByAdmin ? null : self::NOTHING_TO_CANCEL_MESSAGE,
            !$this->isRenewing() => self::NOTHING_TO_CANCEL_MESSAGE,
            default => null,
        };
    }

    // 관리자가 마지막으로 넣은 월 금액. 금액 변경을 예약했으면 예약한 금액이다
    public function getEnteredPrice(): ?int
    {
        return $this->scheduled_monthly_price ?? $this->monthly_price;
    }

    /*
     * 관리자가 월 금액이나 결제 없이 이용을 바꿀 수 없는 이유. 바꿀 수 있거나 바뀌는 값이 없으면 null 이다.
     * 자동결제 키가 없는 서버에서는 금액을 넣지 못하고 결제 없이 이용을 끄지 못한다 (끄면 결제할 방법이 없어 그 센터를 이용할 수 없다)
     */
    public function getTermsRejectedMessage(?int $monthlyPrice, bool $isExempt): ?string
    {
        $isPriceChanged = $monthlyPrice !== $this->getEnteredPrice();
        $isExemptChanged = $isExempt !== $this->isExempt();

        return match (true) {
            !$isPriceChanged && !$isExemptChanged => null,
            $this->hasContract() => self::CONTRACT_TERMS_MESSAGE,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            !TossBilling::isEnabled() && (($isPriceChanged && $monthlyPrice !== null) || ($isExemptChanged && !$isExempt)) => self::KEY_REQUIRED_MESSAGE,
            $monthlyPrice === null && !$isExempt && $this->isPaying() => self::PRICE_NOT_EMPTIABLE_MESSAGE,
            default => null,
        };
    }

    /*
     * 다음 결제로 이용할 기간 [시작일, 마지막 날].
     *   이용하고 있던 센터: 결제한 기간의 다음 날부터다. 늦게 결제해도 결제일이 밀리지 않는다
     *   첫 결제, 이용 종료 뒤 다시 결제: 오늘부터이고 오늘 날짜가 새 결제일이 된다
     */
    public function getNextPeriod(): array
    {
        $startedOn = $this->isRenewing() ? $this->getNextBillingOn() : today();
        $nextBillingOn = self::getBillingDateAfter($startedOn, $this->isRenewing() ? $this->billing_day : $startedOn->day);

        return [$startedOn->toDateString(), $nextBillingOn->subDay()->toDateString()];
    }

    // 결제한 기간이 끝난 다음 날. 다음 이용 기간의 첫날이자 결제일이다 (실패해 다시 결제하는 동안의 시도일은 next_charge_on 이다)
    public function getNextBillingOn(): Carbon
    {
        return Carbon::parse($this->period_ended_on)->addDay();
    }

    // 이 결제일의 다음 달 결제일. 결제 기준일이 없는 달은 말일이다 (31일: 2월 28일, 3월 31일)
    public static function getBillingDateAfter(Carbon $billingOn, int $billingDay): Carbon
    {
        $nextMonth = $billingOn->copy()->startOfMonth()->addMonth();

        return $nextMonth->setDay(min($billingDay, $nextMonth->daysInMonth));
    }

    // 이날 시작하는 이용 기간의 공급가액. 금액 변경을 예약했고 적용하는 날이 됐으면 바꾼 금액이다
    public function getSupplyAmountOn(string $startedOn): int
    {
        return (int) ($this->isScheduledPriceApplied($startedOn) ? $this->scheduled_monthly_price : $this->monthly_price);
    }

    // 이날 시작하는 이용 기간에 예약한 금액을 쓰는지
    public function isScheduledPriceApplied(string $startedOn): bool
    {
        return $this->scheduled_price_on !== null && $this->scheduled_price_on <= $startedOn;
    }

    // 예약한 금액을 지금 금액으로 바꾸는 칸 값
    public function getScheduledPriceValues(): array
    {
        return [
            'monthly_price' => $this->scheduled_monthly_price,
            'scheduled_monthly_price' => null,
            'scheduled_price_on' => null,
        ];
    }

    // 지금 금액을 바꾸면 처음 적용할 결제일. 30일 뒤부터 처음 오는 결제일이다
    public function getPriceChangeOn(): string
    {
        $noticedOn = today()->addDays(self::PRICE_NOTICE_DAYS);
        $billingOn = $this->getNextBillingOn();

        while ($billingOn->lt($noticedOn)) {
            $billingOn = self::getBillingDateAfter($billingOn, $this->billing_day);
        }

        return $billingOn->toDateString();
    }

    /*
     * 이용 종료 안내를 받는 회원과 트레이너. 이 센터 명부와 이어진 회원, 이 센터에서 퇴사하지 않은 트레이너다 (탈퇴한 계정과 지운 명부 행 제외).
     * 게시 알림(Notice::getRecipients)과 달리 지금 센터가 다른 사람도 받는다. 이 센터의 기록이 있어 이용이 끝나는 것을 알아야 한다
     */
    public function getNoticeUsers(): Collection
    {
        return $this->noticeUserQuery()->get();
    }

    public function getNoticeTrainers(): Collection
    {
        return $this->noticeTrainerQuery()->get();
    }

    public function noticeUserQuery(): Builder
    {
        return User::query()->whereHas('centerUsers', fn (Builder $centerUserQuery) => $centerUserQuery
            ->where($centerUserQuery->qualifyColumn('center_id'), $this->center_id));
    }

    public function noticeTrainerQuery(): Builder
    {
        return Trainer::query()->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
            ->where($centerTrainerQuery->qualifyColumn('center_id'), $this->center_id)
            ->where($centerTrainerQuery->qualifyColumn('status'), '!=', CenterTrainerStatus::RESIGNED));
    }

    public function payments()
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    // 가장 최근 결제. 확인 중인 결제가 있으면 그 결제다 (확인이 끝날 때까지 새 결제를 만들지 않는다)
    public function latestPayment()
    {
        return $this->hasOne(SubscriptionPayment::class)->latestOfMany();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
