<?php

namespace App\Models;

use App\Enums\PtProductType;
use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;

// PT 상품. 트레이너는 자기 상품만, 대표는 센터 전체 상품을 만들고 고친다
class PtProduct extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    // 관리자 PT 상품 목록의 노출 배지 (10 PtProduct ADMIN)
    const ADMIN_TOGGLE_FIELDS = ['is_visible'];

    protected $guarded = ['id'];

    protected $casts = [
        'pause_rule' => 'array',
    ];

    // 상품 폼의 기간. valid_days 를 보내면 일수 상품(0 은 기간 없음)이고, 없으면 개월 상품이다
    public static function getPeriodInput(Request $request): array
    {
        return $request->filled('valid_days')
            ? ['valid_days' => $request->integer('valid_days'), 'valid_months' => 0]
            : ['valid_days' => null, 'valid_months' => $request->integer('valid_months')];
    }

    // 두 상품 폼에 종류 칸이 없어 판매 가격으로 정한다. 0원이면 무료 체험이다 (정해야할것 10-B1)
    public static function getTypeByPrice(int $price): string
    {
        return $price === 0 ? PtProductType::TRIAL : PtProductType::NORMAL;
    }

    // 회원이 그 센터에서 그 트레이너에게 예약할 수 있는 상품: 노출하고 지우지 않은 상품 (07 예약 옵션, 시간 칸, 신청)
    public function scopeBookableFor(Builder $query, int $centerId, int $trainerId): void
    {
        $query->where($query->qualifyColumn('center_id'), $centerId)
            ->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->where($query->qualifyColumn('is_visible'), 1);
    }

    // 값을 받는 상품: PT 결제 묶음(NORMAL)이고 가격이 있다. 무료 체험은 값을 받지 않는다 (사용자 지시 11-30, 정해야할것 00-5)
    public function isPaymentProduct(): bool
    {
        return $this->type === PtProductType::NORMAL && (int) $this->price > 0;
    }

    /*
     * 회원앱에서 예약 신청 때 토스페이먼츠로 결제하는 상품: 값을 받는 상품이고 센터가 앱 결제를 받는다 (Center::receivesAppPayment).
     * 운영서버에서 토스페이먼츠 키가 없는 센터는 결제 없이 신청하고 값은 센터에서 받는다 (사용자 결정 12-11, 정해야할것 00-5). 로컬과 개발서버는 모든 센터가 결제한다.
     * 운영서버는 센터 키를 읽으므로 목록에서 부를 때는 센터와 키를 같이 싣는다
     */
    public function requiresAppPayment(): bool
    {
        return $this->isPaymentProduct() && $this->center->receivesAppPayment();
    }

    // 회당 금액 (원 아래 버림). 대표 PT 상품 카드 "회당"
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

    // 이 상품을 고른 예약 신청 (07)
    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }
}
