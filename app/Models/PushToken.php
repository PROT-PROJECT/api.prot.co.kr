<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PushToken extends BaseModel
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function register(Model $account, string $token): void
    {
        static::query()->upsert(
            [['token' => $token, 'account_type' => $account->getMorphClass(), 'account_id' => $account->getKey()]],
            ['token'],
            ['account_type', 'account_id', 'updated_at'],
        );
    }

    public static function unregister(Model $account, string $token): void
    {
        static::query()->whereMorphedTo('account', $account)->where('token', $token)->delete();
    }

    public function account()
    {
        return $this->morphTo();
    }
}
