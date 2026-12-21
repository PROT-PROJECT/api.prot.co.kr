<?php

namespace App\Models;

use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Enums\TrainerUserSource;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class PtTicket extends BaseModel
{
    use FiltersByDays, HasFactory, SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function createForBooking(PtBooking $ptBooking, PtProduct $ptProduct, Carbon $acceptedAt): static
    {
        $startedOn = $acceptedAt->copy()->startOfDay();

        $ptTicket = static::query()->create([
            'center_id' => $ptBooking->center_id,
            'center_user_id' => $ptBooking->center_user_id,
            'trainer_id' => $ptBooking->trainer_id,
            'pt_product_id' => $ptProduct->id,
            'name' => $ptProduct->name,
            'type' => $ptProduct->type,
            'lesson_count' => $ptProduct->lesson_count,
            'lesson_minutes' => $ptProduct->lesson_minutes,
            'price' => $ptProduct->price,
            'started_on' => $startedOn->toDateString(),
            'expired_on' => $startedOn->copy()->addMonthsNoOverflow($ptProduct->valid_months)->toDateString(),
        ]);

        TrainerUser::query()->firstOrCreate(
            ['trainer_id' => $ptBooking->trainer_id, 'center_user_id' => $ptBooking->center_user_id],
            ['source' => TrainerUserSource::TICKET, 'created_at' => $acceptedAt, 'updated_at' => $acceptedAt],
        );

        return $ptTicket;
    }

    public function scopeAlive(Builder $query): void
    {
        $today = today()->toDateString();

        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('started_on'), '<=', $today)
            ->where($query->qualifyColumn('expired_on'), '>=', $today)
            ->hasRemaining();
    }

    public function scopeEndsAfter(Builder $query, string $date): void
    {
        $query->whereNull($query->qualifyColumn('refunded_at'))
            ->where($query->qualifyColumn('expired_on'), '>', $date)
            ->hasRemaining();
    }

    public function scopeEnded(Builder $query): void
    {
        $query->where(fn (Builder $endedQuery) => $endedQuery
            ->whereNotNull($endedQuery->qualifyColumn('refunded_at'))
            ->orWhere($endedQuery->qualifyColumn('expired_on'), '<', today()->toDateString())
            ->orWhereNot(fn (Builder $remainingQuery) => $remainingQuery->hasRemaining()));
    }

    public function scopeHasRemaining(Builder $query): void
    {
        $usedCount = Lesson::query()
            ->selectRaw('count(*)')
            ->whereColumn('lessons.pt_ticket_id', $query->qualifyColumn('id'))
            ->usesTicket();

        $query->where($usedCount, '<', DB::raw($query->qualifyColumn('lesson_count')));
    }

    public static function countCreatedWithin(int $centerId, string $startedOn, string $endedOn): int
    {
        return static::query()
            ->where('center_id', $centerId)
            ->whereWithinDays('created_at', $startedOn, $endedOn)
            ->count();
    }

    public function scopeWithUsedCount(Builder $query): void
    {
        $query->withCount(['lessons as used_count' => fn (Builder $lessonQuery) => $lessonQuery->usesTicket()]);
    }

    public function scopeUsableFor(Builder $query, int $centerUserId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_user_id'), $centerUserId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereNull($query->qualifyColumn('refunded_at'));
    }

    public function scopeWithPendingBookingCount(Builder $query): void
    {
        $query->withCount(['ptBookings as pending_booking_count' => fn ($ptBookingQuery) => $ptBookingQuery->where('status', PtBookingStatus::PENDING)]);
    }

    public function getBookableCount(): int
    {
        $pendingBookingCount = $this->pending_booking_count ?? $this->ptBookings()->where('status', PtBookingStatus::PENDING)->count();

        return $this->getRemainingCount() - $pendingBookingCount;
    }

    public function scopeWhereReturned(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('deleted_at'))
            ->whereHas('ptBookings', fn (Builder $ptBookingQuery) => $ptBookingQuery
                ->where($ptBookingQuery->qualifyColumn('status'), PtBookingStatus::CANCELED)
                ->whereNotNull($ptBookingQuery->qualifyColumn('pt_product_id')))
            ->whereDoesntHave('lessons', fn (Builder $lessonQuery) => $lessonQuery->usesTicket());
    }

    public function getUnusableMessage(): ?string
    {
        if ($this->refunded_at !== null) {
            return '환불한 이용권입니다.';
        }

        if ($this->trashed()) {
            return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
        }

        return null;
    }

    public function getLessonRejectedMessage(string $scheduledStartedAt, bool $checksPeriod = true, bool $checksRemaining = true): ?string
    {
        $unusableMessage = $this->getUnusableMessage();

        if ($unusableMessage) {
            return $unusableMessage;
        }

        if ($checksRemaining && $this->getRemainingCount() < 1) {
            return PtBooking::NO_REMAINING_MESSAGE;
        }

        if ($checksPeriod && !$this->coversDate(Carbon::parse($scheduledStartedAt)->toDateString())) {
            return PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE;
        }

        return null;
    }

    public function decrementRoundsAfter(int $round): void
    {
        $this->lessons()->usesTicket()->where('round', '>', $round)->decrement('round');
    }

    public function returnIfUnusedTrial(): void
    {
        if ($this->type !== PtProductType::TRIAL || $this->trashed()) {
            return;
        }

        $isUsed = $this->lessons()->usesTicket()->exists()
            || $this->ptBookings()->where('status', PtBookingStatus::PENDING)->exists();

        if (!$isUsed) {
            $this->delete();
        }
    }

    public function coversDate(string $date): bool
    {
        return $this->started_on <= $date && $date <= $this->expired_on;
    }

    public function getUsedCount(): int
    {
        return $this->used_count ?? $this->lessons()->usesTicket()->count();
    }

    public function getRemainingCount(?int $usedCount = null): int
    {
        return $this->lesson_count - ($usedCount ?? $this->getUsedCount());
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    public function ptProduct()
    {
        return $this->belongsTo(PtProduct::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function lessons()
    {
        return $this->hasMany(Lesson::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }
}
