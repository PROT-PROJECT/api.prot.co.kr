<?php

namespace App\Models;

use App\Traits\CreatesWithUniqueCode;
use App\Traits\HasCurrentCenter;
use App\Traits\HashesPassword;
use App\Traits\JoinsByContact;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;

class Owner extends Authenticatable implements JWTSubject
{
    use HasFactory, SoftDeletes, CreatesWithUniqueCode, JoinsByContact, HasCurrentCenter, HashesPassword;

    protected $guarded = ["id"];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    public function canUseCenter(Center $center): bool
    {
        return $center->owner_id === $this->id;
    }

    public function isTokenIssuedBeforePasswordChange(int $issuedAt): bool
    {
        return $this->password_changed_at !== null && $issuedAt < Carbon::parse($this->password_changed_at)->timestamp;
    }

    public function ownedCenters()
    {
        return $this->hasMany(Center::class);
    }

    public function addCenter(array|\ArrayAccess $data): Center
    {
        $center = Center::createWithCode([
            'owner_id' => $this->id,
            'name' => $data['center_name'],
            'business_number' => $data['business_number'],
            'address' => $data['address'],
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
        ]);

        $this->update(['center_id' => $center->id]);

        return $center;
    }
}
