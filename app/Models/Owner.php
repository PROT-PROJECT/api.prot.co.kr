<?php

namespace App\Models;

use App\Services\ErasureLedger;
use App\Services\SubscriptionBilling;
use App\Traits\CreatesWithUniqueCode;
use App\Traits\ErasesMedia;
use App\Traits\HasCurrentCenter;
use App\Traits\HashesPassword;
use App\Traits\RevokesTokensOnPasswordChange;
use App\Traits\JoinsByContact;
use App\Traits\RecordsConsents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tymon\JWTAuth\Contracts\JWTSubject;

/*
 * 센터 대표 계정. 회원(User)과 테이블(owners), 가드(owner), 로그인 API(/api/owner/sign-in, 헬스장 코드와 비밀번호)를 따로 쓴다.
 * 대표 API(/api/owner/...)는 owner 미들웨어(OwnerMiddleware)가 이 가드의 토큰으로만 통과시킨다.
 * centers.owner_id 가 이 표를 가리킨다. 휴대폰 중복은 이 표 안에서만 본다 (JoinsByContact). 대표 웹에는 알림 화면이 없어 알림을 받지 않는다
 */
class Owner extends Authenticatable implements JWTSubject
{
    // CreatesWithUniqueCode 는 가입 때 이메일 unique 위반을 고르는 isUniqueViolationOf 에 쓴다
    use HasFactory, SoftDeletes, CreatesWithUniqueCode, JoinsByContact, HasCurrentCenter, HashesPassword, RevokesTokensOnPasswordChange, RecordsConsents, ErasesMedia;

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
     * 직접 탈퇴한 대표 가운데 복구 기간(REJOIN_BLOCKED_DAYS)이 지났고 아직 다 지우지 않은 계정. 회원, 트레이너와 같은 기간이다.
     * 관리자가 지운 대표(withdrawn_at 없음)는 지우지 않는다
     */
    public function scopeWherePersonalInfoErasable(Builder $query): void
    {
        $query->onlyTrashed()
            ->whereNotNull('withdrawn_at')
            ->where('deleted_at', '<=', now()->subDays(self::REJOIN_BLOCKED_DAYS))
            ->whereNull('personal_info_erased_at');
    }

    /*
     * 개인정보를 지운다. 계정 행은 센터와 거래 기록이 가리켜서 남기고 이름, 연락처, 이메일, 비밀번호를 지운다. 동의 기록과 센터의 기록(명부, 결제, 정산)은 남긴다.
     * 직접 쓴 메시지와 본사 문의, 등록한 결제 카드를 지운다. 신고를 처리하기 전인 대화의 메시지와 연락처는 처리한 뒤에 지운다 (회원과 같다)
     */
    public function erasePersonalInfo(): void
    {
        ErasureLedger::record($this);

        ContactVerification::query()
            ->where('contact', $this->contact)
            ->where('account_type', $this->getMorphClass())
            ->where('updated_at', '<', now()->subMinutes(ContactVerification::VERIFIED_TTL_MINUTES))
            ->delete();

        DB::transaction(function () {
            CenterSubscription::query()
                ->whereIn('center_id', Center::withTrashed()->where('owner_id', $this->id)->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get()
                ->each(fn (CenterSubscription $subscription) => app(SubscriptionBilling::class)->stopBilling($subscription));
        });

        foreach (['notifications', 'notification_settings', 'push_tokens', 'client_errors'] as $table) {
            DB::table($table)->where('account_type', $this->getMorphClass())->where('account_id', $this->id)->delete();
        }
        DB::table('owner_support_inquiries')->where('owner_id', $this->id)->delete();

        $written = fn () => Message::query()->where('sender_type', $this->getMorphClass())->where('sender_id', $this->id);
        $isAccused = $written()->whereHas('conversation.reports', fn (Builder $reports) => $reports->pending())->exists();

        DB::table('owners')->where('id', $this->id)->update([
            'name' => User::ERASED_NAME,
            'contact' => $isAccused ? $this->contact : null,
            'email' => null,
            'password' => '',
            'updated_at' => now(),
        ]);

        $written()->whereDoesntHave('conversation.reports', fn (Builder $reports) => $reports->pending())
            ->eachById(function (Message $message) {
                // 파일을 지우지 못하면 메시지도 남겨 다음 날 다시 지운다
                if ($this->eraseMedia($message)) {
                    $message->delete();
                }
            });

        throw_if($this->remainingMediaIds, RuntimeException::class, '저장소에서 지우지 못한 파일이 있습니다. media id: ' . implode(', ', $this->remainingMediaIds));

        if (!$written()->exists()) {
            DB::table('owners')->where('id', $this->id)->update(['contact' => null, 'personal_info_erased_at' => now()]);
        }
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
            'processing_agreement_required' => true,
        ]);

        $this->update(['center_id' => $center->id]);

        return $center;
    }
}
