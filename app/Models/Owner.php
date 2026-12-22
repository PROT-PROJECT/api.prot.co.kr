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

/*
 * 센터 대표 계정. 회원(User)과 테이블(owners), 가드(owner), 로그인 API(/api/owner/sign-in, 헬스장 코드와 비밀번호)를 따로 쓴다.
 * 대표 API(/api/owner/...)는 owner 미들웨어(OwnerMiddleware)가 이 가드의 토큰으로만 통과시킨다.
 * centers.owner_id 가 이 표를 가리킨다. 휴대폰 중복은 이 표 안에서만 본다 (JoinsByContact). 대표 웹에는 알림 화면이 없어 알림을 받지 않는다
 */
class Owner extends Authenticatable implements JWTSubject
{
    // CreatesWithUniqueCode 는 가입 때 이메일 unique 위반을 고르는 isUniqueViolationOf 에 쓴다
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

    /*
     * 지금 센터(지금 보고 있는 지점)는 내 지점이어야 한다. 화면이 보낸 센터나 저장된 지금 센터가 다른 대표의 지점이면 지금 센터가 없는 것으로 보고,
     * 대표 API 는 '선택한 헬스장이 없습니다.' 로 끝낸다 (ApiController::getCurrentCenterOrFail)
     */
    public function canUseCenter(Center $center): bool
    {
        return $center->owner_id === $this->id;
    }

    /*
     * 비밀번호를 바꾸기 전에 발급한 토큰인지 ($issuedAt 은 토큰의 발급 시각 iat, 초). 바꾼 적이 없으면 false 다 (정해야할것 01-M, OwnerMiddleware)
     * 바꾼 시각은 초까지 저장해서, 바꾼 그 초에 발급한 토큰은 막지 않는다 (비밀번호를 바꾸고 바로 로그인한 토큰이 막히지 않게)
     */
    public function isTokenIssuedBeforePasswordChange(int $issuedAt): bool
    {
        return $this->password_changed_at !== null && $issuedAt < Carbon::parse($this->password_changed_at)->timestamp;
    }

    // 가진 지점
    public function ownedCenters()
    {
        return $this->hasMany(Center::class);
    }

    /*
     * 지점을 더하고 지금 센터를 그 지점으로 바꾼다 (센터 가입 AuthController signUp, 지점 추가 CenterController store). 부르는 쪽 트랜잭션 안에서 부른다.
     * 헬스장 코드는 Center::createWithCode 가 발급하고, 운영 시간과 상담 시간은 Center 생성 이벤트가 만든다.
     * $data 는 center_name, business_number, address 와 있으면 latitude, longitude (Owner\AuthRequest signUp, Owner\CenterRequest store 의 검증값)
     */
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
