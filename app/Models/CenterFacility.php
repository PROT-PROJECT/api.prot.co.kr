<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

// 센터 편의시설. 대표가 헬스장 정보에서 칩 순서대로 저장하고 순서는 작은 값이 먼저다 (isOrderDescending 기본값)
class CenterFacility extends BaseModel
{
    use AutoOrder, HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
