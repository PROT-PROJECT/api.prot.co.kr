<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class MembershipProduct extends BaseModel
{
    use AutoOrder, HasFactory, SoftDeletes;

    const ADMIN_TOGGLE_FIELDS = ['is_visible'];

    protected $guarded = ['id'];

    protected $casts = [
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
