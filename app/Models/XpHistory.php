<?php

namespace App\Models;

class XpHistory extends BaseModel
{
    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function checkIn()
    {
        return $this->belongsTo(CheckIn::class);
    }
}
