<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class CenterTossKey extends BaseModel
{
    use HasFactory, SoftDeletes;

    const CLIENT_KEY_PREFIX = 'live_gck_';

    const SECRET_KEY_PREFIX = 'live_gsk_';

    const KEY_MAX_LENGTH = 100;

    protected $guarded = ['id'];

    protected $casts = [
        'secret_key' => 'encrypted',
    ];

    protected $hidden = ['secret_key'];

    public static function register(Center $center, string $clientKey, string $secretKey): static
    {
        static::query()->where('center_id', $center->id)->where('client_key', '!=', $clientKey)->delete();

        $tossKey = static::withTrashed()->firstOrNew(['center_id' => $center->id, 'client_key' => $clientKey]);
        $tossKey->client_key = $clientKey;
        $tossKey->secret_key = $secretKey;
        $tossKey->deleted_at = null;
        $tossKey->save();

        return $tossKey;
    }

    public static function unregister(Center $center): void
    {
        static::query()->where('center_id', $center->id)->delete();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
