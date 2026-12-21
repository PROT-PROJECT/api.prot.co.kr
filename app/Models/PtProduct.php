<?php

namespace App\Models;

use App\Enums\PtProductType;
use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class PtProduct extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    const ADMIN_TOGGLE_FIELDS = ['is_visible'];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getTypeByPrice(int $price): string
    {
        return $price === 0 ? PtProductType::TRIAL : PtProductType::NORMAL;
    }

    public function scopeBookableFor(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->where($query->qualifyColumn('is_visible'), 1);
    }

    public function isPaymentProduct(): bool
    {
        return $this->type === PtProductType::NORMAL && (int) $this->price > 0;
    }

    public function requiresAppPayment(): bool
    {
        return $this->isPaymentProduct() && $this->center->receivesAppPayment();
    }

    public function getPricePerLesson(): int
    {
        return intdiv($this->price, $this->lesson_count);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function ptTickets()
    {
        return $this->hasMany(PtTicket::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }
}
