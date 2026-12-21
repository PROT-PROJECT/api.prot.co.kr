<?php

namespace App\Models;

class ConsentRecord extends BaseModel
{
    const CURRENT_VERSION = '2027-01-01';

    protected $guarded = ['id'];

    public function account()
    {
        return $this->morphTo();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
