<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NoticeView extends BaseModel
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function record(Notice $notice, Model $account): void
    {
        static::query()->insertOrIgnore([
            'notice_id' => $notice->id,
            'account_type' => $account->getMorphClass(),
            'account_id' => $account->getKey(),
            'viewed_on' => today()->toDateString(),
        ]);
    }

    public function notice()
    {
        return $this->belongsTo(Notice::class)->withTrashed();
    }

    public function account()
    {
        return $this->morphTo();
    }
}
