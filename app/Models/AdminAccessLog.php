<?php

namespace App\Models;

use App\Traits\FiltersByDays;

class AdminAccessLog extends BaseModel
{
    use FiltersByDays;

    const REASON_MAX_LENGTH = 200;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function record(Admin $admin, string $targetType, int $targetId, string $purpose, string $reason): static
    {
        return static::query()->create([
            'admin_id' => $admin->id,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'purpose' => $purpose,
            'reason' => $reason,
        ]);
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class)->withTrashed();
    }
}
