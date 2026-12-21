<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class TrainerCertificate extends BaseModel
{
    use HasFactory;

    const VERIFIED_FIELDS = ['name', 'issuer', 'acquired_year'];

    const NOT_FOUND_MESSAGE = '자격증을 찾을 수 없습니다. 프로필 편집을 다시 열어주세요.';

    const NAME_MAX_LENGTH = 50;
    const ISSUER_MAX_LENGTH = 50;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function trainerProfile()
    {
        return $this->belongsTo(TrainerProfile::class);
    }
}
