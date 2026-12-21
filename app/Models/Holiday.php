<?php

namespace App\Models;

use App\Enums\Weekday;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Holiday extends BaseModel
{
    use HasFactory;

    const NAME_MAX_LENGTH = 20;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getWeekdayOf(Carbon $date): string
    {
        if (static::query()->where('date', $date->toDateString())->exists()) {
            return Weekday::HOLIDAY;
        }

        return Weekday::of($date);
    }
}
