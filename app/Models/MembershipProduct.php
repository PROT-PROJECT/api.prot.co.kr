<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

// 센터 회원권 상품. 순서는 추가한 순서다 (새 상품이 맨 뒤, isOrderDescending 기본값)
class MembershipProduct extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    // 관리자 회원권 상품 목록의 노출 배지. PT 상품과 같이 노출로 걸러 보는 목록이다 (00 MembershipProduct ADMIN 필터 is_visible)
    const ADMIN_TOGGLE_FIELDS = ['is_visible'];

    protected $guarded = ['id'];

    protected $casts = [
        'pause_rule' => 'array',
    ];

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }
}
