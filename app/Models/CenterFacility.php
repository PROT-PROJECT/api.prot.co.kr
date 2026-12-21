<?php

namespace App\Models;

use App\Traits\AutoOrder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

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
