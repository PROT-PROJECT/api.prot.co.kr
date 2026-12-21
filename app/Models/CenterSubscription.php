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

class CenterSubscription extends BaseModel
{
    const PRICE_NOTICE_DAYS = 30;

    const NOT_ENABLED_MESSAGE = '지금은 이용요금을 결제할 수 없습니다. 프로티에 문의해주세요.';

    const PRICE_REQUIRED_MESSAGE = '이용요금이 등록되지 않은 헬스장입니다. 프로티에 도입을 문의해주세요.';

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

    const EXEMPT_FILTER = 'exempt';

    const CONFIRMING_MESSAGE = '결제 결과를 확인하고 있습니다. 잠시 뒤 다시 시도해주세요.';

    protected $guarded = ['id'];

    protected $casts = [
        'billing_key' => 'encrypted',
    ];

    protected $hidden = ['billing_key'];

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

    public function isUsable(): bool
    {
        return $this->isExempt()
            || in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true)
            || ($this->status === SubscriptionStatus::CANCEL_RESERVED && !$this->isPeriodEnded());
    }

    public function scopeWhereUsable(Builder $query): void
    {
        $query->where(fn (Builder $usableQuery) => $usableQuery
            ->where($query->qualifyColumn('is_exempt'), 1)
            ->orWhereIn($query->qualifyColumn('status'), [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE])
            ->orWhere(fn (Builder $reservedQuery) => $reservedQuery
                ->where($query->qualifyColumn('status'), SubscriptionStatus::CANCEL_RESERVED)
                ->where($query->qualifyColumn('period_ended_on'), '>=', today()->toDateString())));
    }

    public function scopeWhereChargeable(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE])
            ->where($query->qualifyColumn('is_exempt'), 0)
            ->where($query->qualifyColumn('next_charge_on'), '<=', today()->toDateString())
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->whereNull($centerQuery->qualifyColumn('deleted_at')));
    }

    public function scopeWhereCancelExpired(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), SubscriptionStatus::CANCEL_RESERVED)
            ->where($query->qualifyColumn('period_ended_on'), '<', today()->toDateString());
    }

    public function isCancelExpired(): bool
    {
        return $this->status === SubscriptionStatus::CANCEL_RESERVED && $this->isPeriodEnded();
    }

    public function isExempt(): bool
    {
        return (int) $this->is_exempt === 1;
    }

    public function isPaying(): bool
    {
        return !$this->isExempt()
            && in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE, SubscriptionStatus::CANCEL_RESERVED], true);
    }

    public function isDeletable(): bool
    {
        return !$this->isPaying() && !$this->hasConfirmingPayment();
    }

    public function scopeWhereStatusFilter(Builder $query, string $status): void
    {
        $query->where($query->qualifyColumn('is_exempt'), $status === self::EXEMPT_FILTER ? 1 : 0)
            ->when($status !== self::EXEMPT_FILTER, fn (Builder $statusQuery) => $statusQuery->where($statusQuery->qualifyColumn('status'), $status));
    }

    public function needsPayment(): bool
    {
        return in_array($this->status, [SubscriptionStatus::PENDING, SubscriptionStatus::PAST_DUE, SubscriptionStatus::ENDED], true);
    }

    public function isRenewing(): bool
    {
        return in_array($this->status, [SubscriptionStatus::ACTIVE, SubscriptionStatus::PAST_DUE], true);
    }

    public function getNewBillingDay(): ?int
    {
        return $this->needsPayment() && !$this->isRenewing() ? today()->day : null;
    }

    public function isPeriodEnded(): bool
    {
        return $this->period_ended_on < today()->toDateString();
    }

    public function hasConfirmingPayment(): bool
    {
        return $this->payments()->where('status', SubscriptionPaymentStatus::CONFIRMING)->exists();
    }

    public function getPaymentRejectedMessage(?array $agreedTerms): ?string
    {
        return match (true) {
            !TossBilling::isEnabled() => self::NOT_ENABLED_MESSAGE,
            $this->monthly_price === null => self::PRICE_REQUIRED_MESSAGE,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            !$this->needsPayment() => self::NOTHING_TO_PAY_MESSAGE,
            $this->billing_key === null => self::CARD_REQUIRED_MESSAGE,
            default => $this->getAgreementRejectedMessage($agreedTerms),
        };
    }

    public function getCardRejectedMessage(?array $agreedTerms): ?string
    {
        return match (true) {
            !TossBilling::isEnabled() => self::NOT_ENABLED_MESSAGE,
            $this->monthly_price === null => self::PRICE_REQUIRED_MESSAGE,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            $this->status === SubscriptionStatus::CANCEL_RESERVED => self::CARD_OF_CANCELED_MESSAGE,
            default => $this->getAgreementRejectedMessage($agreedTerms),
        };
    }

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

    public function getEnteredPrice(): ?int
    {
        return $this->scheduled_monthly_price ?? $this->monthly_price;
    }

    public function getTermsRejectedMessage(?int $monthlyPrice, bool $isExempt): ?string
    {
        $isPriceChanged = $monthlyPrice !== $this->getEnteredPrice();
        $isExemptChanged = $isExempt !== $this->isExempt();

        return match (true) {
            !$isPriceChanged && !$isExemptChanged => null,
            $this->hasConfirmingPayment() => self::CONFIRMING_MESSAGE,
            !TossBilling::isEnabled() && (($isPriceChanged && $monthlyPrice !== null) || ($isExemptChanged && !$isExempt)) => self::KEY_REQUIRED_MESSAGE,
            $monthlyPrice === null && !$isExempt && $this->isPaying() => self::PRICE_NOT_EMPTIABLE_MESSAGE,
            default => null,
        };
    }

    public function getNextPeriod(): array
    {
        $startedOn = $this->isRenewing() ? $this->getNextBillingOn() : today();
        $nextBillingOn = self::getBillingDateAfter($startedOn, $this->isRenewing() ? $this->billing_day : $startedOn->day);

        return [$startedOn->toDateString(), $nextBillingOn->subDay()->toDateString()];
    }

    public function getNextBillingOn(): Carbon
    {
        return Carbon::parse($this->period_ended_on)->addDay();
    }

    public static function getBillingDateAfter(Carbon $billingOn, int $billingDay): Carbon
    {
        $nextMonth = $billingOn->copy()->startOfMonth()->addMonth();

        return $nextMonth->setDay(min($billingDay, $nextMonth->daysInMonth));
    }

    public function getSupplyAmountOn(string $startedOn): int
    {
        return (int) ($this->isScheduledPriceApplied($startedOn) ? $this->scheduled_monthly_price : $this->monthly_price);
    }

    public function isScheduledPriceApplied(string $startedOn): bool
    {
        return $this->scheduled_price_on !== null && $this->scheduled_price_on <= $startedOn;
    }

    public function getScheduledPriceValues(): array
    {
        return [
            'monthly_price' => $this->scheduled_monthly_price,
            'scheduled_monthly_price' => null,
            'scheduled_price_on' => null,
        ];
    }

    public function getPriceChangeOn(): string
    {
        $noticedOn = today()->addDays(self::PRICE_NOTICE_DAYS);
        $billingOn = $this->getNextBillingOn();

        while ($billingOn->lt($noticedOn)) {
            $billingOn = self::getBillingDateAfter($billingOn, $this->billing_day);
        }

        return $billingOn->toDateString();
    }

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

    public function latestPayment()
    {
        return $this->hasOne(SubscriptionPayment::class)->latestOfMany();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
