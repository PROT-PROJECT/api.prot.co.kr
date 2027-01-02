<?php

namespace App\Models;

use Illuminate\Support\Facades\DB;
use App\Services\MemberGrowth;
use App\Traits\ErasesPersonalInfo;
use App\Traits\HasCurrentCenter;
use App\Traits\JoinsByContact;
use App\Traits\ReceivesNotifications;
use App\Traits\RecordsConsents;
use App\Traits\SuspendsAccount;
use App\Traits\UseMedia;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\MediaLibrary\HasMedia;
use Tymon\JWTAuth\Contracts\JWTSubject;

/*
 * 회원 계정. 휴대폰 인증으로 회원앱에 로그인한다 (기본 가드 api). 트레이너(Trainer), 대표(Owner), 관리자(Admin)는 표와 가드를 따로 쓴다.
 * 휴대폰 중복은 이 표 안에서만 본다 (JoinsByContact)
 */
class User extends Authenticatable implements HasMedia, JWTSubject
{
    use HasApiTokens, HasFactory, UseMedia, SoftDeletes, JoinsByContact, ReceivesNotifications, HasCurrentCenter, ErasesPersonalInfo, SuspendsAccount, RecordsConsents;

    protected $guarded = ["id"];

    protected $collection = 'img';

    const NICKNAME_TAKEN_MESSAGE = '이미 사용 중인 닉네임입니다.';

    const NICKNAME_CHARS_MESSAGE = '닉네임은 한글, 영문, 숫자만 사용할 수 있습니다.';

    const NICKNAME_BANNED_MESSAGE = '사용할 수 없는 닉네임입니다.';

    // 운영진 사칭과 욕설. 소문자로 바꾸고 숫자를 뺀 닉네임에 들어 있으면 받지 않는다. Spring NicknamePolicy 와 같은 목록이다
    const NICKNAME_BANNED_WORDS = [
        '관리자', '운영자', '운영진', '고객센터', '고객상담', '프로티', '트레이너', '대표', '공식', 'admin', 'official', 'trainer',
        '씨발', '시발', '씨팔', '시팔', '씨바', '쓰발', '병신', '븅신', '지랄', '좆', '존나', '개새', '새끼야', '미친놈', '미친년', '썅', '닥쳐', '꺼져',
        '느금', '애미', '창녀', '섹스', 'fuck', 'shit', 'bitch', 'asshole', 'porn',
    ];

    // 다른 낱말에 섞여 나올 수 있어 닉네임 전체가 같을 때만 막는다
    const NICKNAME_BANNED_EXACT = ['prot', 'sex', '자지', '보지'];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key-value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
    ];

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('img')->singleFile();
    }

    public function img()
    {
        $this->collection = 'img';
        return $this;
    }

    // 계정을 복구할 수 있는 마지막 시각 (계정복구 모달)
    public function getRestorableUntil(): string
    {
        return Carbon::parse($this->deleted_at)->addDays(self::REJOIN_BLOCKED_DAYS)->toDateTimeString();
    }

    // 닉네임을 새로 정하거나 바꿀 때 받지 않는 이유. 받을 수 있으면 null
    public function getNicknameRejection(string $nickname): ?string
    {
        if (!preg_match('/\A[가-힣a-zA-Z0-9]+\z/u', $nickname)) {
            return self::NICKNAME_CHARS_MESSAGE;
        }

        $plain = preg_replace('/[0-9]+/', '', mb_strtolower($nickname));

        // 욕설 조각이 들어 있지만 흔히 쓰는 낱말은 빼고 검사한다 (PushIt, 시발점)
        if (Str::contains(str_replace(['push', '시발점'], ' ', $plain), self::NICKNAME_BANNED_WORDS) || in_array($plain, self::NICKNAME_BANNED_EXACT, true)) {
            return self::NICKNAME_BANNED_MESSAGE;
        }

        // 트레이너, 대표의 이름을 써서 사칭하지 못하게 한다. 본인 성함은 그대로 쓸 수 있다
        if ($nickname !== $this->name && (Trainer::query()->where('name', $nickname)->exists() || Owner::query()->where('name', $nickname)->exists())) {
            return self::NICKNAME_BANNED_MESSAGE;
        }

        // 탈퇴하고 복구 기간이 남은 계정의 닉네임도 쓰는 중이다. 개인정보를 지우면 닉네임이 비어 다시 쓸 수 있다
        $isTaken = static::withTrashed()->whereKeyNot($this->getKey())->whereRaw('lower(nickname) = ?', [mb_strtolower($nickname)])->exists();

        return $isTaken ? self::NICKNAME_TAKEN_MESSAGE : null;
    }

    public function withdraw(?string $reason): void
    {
        $this->update(['withdraw_reason' => $reason]);
        // 기기 토큰은 deleted 이벤트가 지운다 (ReceivesNotifications)
        $this->delete();
    }

    /*
     * 탈퇴 7일 뒤 지우는 회원의 값: 닉네임, 문의(사진 포함), 리뷰, 운동 기록, 예약과 상담의 요청 사항 글, 차단.
     * 글은 명부 행으로 남아 있어서 센터를 옮기기 전 명부 행과 대표가 지운 명부 행의 것도 같이 지운다.
     * 명부 행과 계정 연결(center_users.user_id)은 남긴다. 다시 가입하면 탈퇴한 계정과 이어진 행을 지우고 새 행을 만든다 (정해야할것 01-F)
     */
    protected function eraseOwnRecords(): void
    {
        $this->update(['nickname' => null, 'nickname_changed_at' => null]);
        $this->eraseGrowth();

        // 카카오, Apple 연결을 지운다. 정지했거나 신고를 확인 중인 계정은 연락처처럼 남겨 다시 가입하지 못하게 한다
        if (!$this->isSuspended() && !$this->hasPendingReport()) {
            DB::table('user_social_accounts')->where('user_id', $this->id)->delete();
        }

        PtHealthRecord::query()->where('user_id', $this->id)->get()->each->deleteAndWithdraw();

        // 지점 제공 동의를 철회해 연결이 끊긴 명부(withdrawn_user_id)에 남긴 기록도 지운다
        $centerUserIds = CenterUser::withTrashed()->where(fn (Builder $query) => $query->where('user_id', $this->id)->orWhere('withdrawn_user_id', $this->id))->pluck('id');

        Inquiry::query()->whereIn('center_user_id', $centerUserIds)->eachById(function (Inquiry $inquiry) {
            if ($this->eraseMedia($inquiry)) {
                $inquiry->delete();
            }
        });
        Review::query()->whereIn('center_user_id', $centerUserIds)->delete();
        Lesson::query()->whereIn('center_user_id', $centerUserIds)->whereNotNull('satisfaction_opinion')->update(['satisfaction_opinion' => null]);

        $workouts = Workout::query()->whereIn('center_user_id', $centerUserIds);
        WorkoutSet::query()->whereIn('workout_id', $workouts->clone()->select('id'))->delete();
        $workouts->delete();

        // 출석은 이름과 입장, 퇴장 시각만 분리해 보관 기간 동안 두고 원본은 지운다
        CheckInRetention::separate($centerUserIds);

        foreach ([PtBooking::class, PtBookingOrder::class, Consultation::class] as $requestClass) {
            $requestClass::query()->whereIn('center_user_id', $centerUserIds)->whereNotNull('description')->update(['description' => null]);
        }

        // 상담 결과는 담당자가 회원에 대해 적은 글이라 설명과 같이 지운다
        Consultation::query()->whereIn('center_user_id', $centerUserIds)->whereNotNull('result')->update(['result' => null]);

        // 예약 변경·취소 요청에 회원이 적은 사유 (회차 복구 사유는 트레이너가 적은 글이다)
        DB::table('lesson_requests')->whereIn('center_user_id', $centerUserIds)->where('type', '!=', 'RESTORE')->update(['reason' => null]);

        $this->blocks()->delete();
        TrainerBlock::query()->where('user_id', $this->id)->delete();
    }

    // 계정에 딸린 출석 횟수, 경험치, 칭호를 지운다. 헬스장 명부의 출석 기록(check_ins)은 eraseOwnRecords 가 이름과 시각만 분리 보관하고 지운다 (CheckInRetention)
    public function eraseGrowth(): void
    {
        $this->xpHistories()->delete();
        $this->forceFill(['xp' => 0, 'attendance_count' => 0, 'representative_title' => null, 'kept_title' => null])->saveQuietly();
    }

    public function centerUsers()
    {
        return $this->hasMany(CenterUser::class);
    }

    /*
     * 출석 기록으로 누적 XP 와 누적 출석일을 다시 세어 남긴다 (MemberGrowth). 칭호를 얻은 회원 수를 셀 때 쓴다
     * 출석이 생기거나(체크인) 바뀌거나(관리자 수정, 삭제) 시더가 출석을 만든 뒤 부른다
     */
    public function refreshGrowth(): void
    {
        // 개인정보를 지운 계정은 남아 있는 헬스장 출석 기록으로 다시 세지 않는다
        if ($this->isPersonalInfoErased()) {
            return;
        }

        $this->forceFill([
            'xp' => (int) $this->xpHistories()->sum('xp'),
            'attendance_count' => MemberGrowth::of($this)->attendanceCount,
        ])->saveQuietly();
    }

    public function xpHistories()
    {
        return $this->hasMany(XpHistory::class);
    }

    /*
     * 지금 센터로 쓸 수 있는지. 저장된 지금 센터(가입, 헬스장 변경에서 고른 센터)는 그대로 쓰고,
     * 다른 센터는 이 계정과 이어진 명부 행이 있어야 쓴다 (다른 기기에서 헬스장을 바꾼 뒤 이 기기가 보던 센터. 대표가 지운 명부 행은 빠진다).
     * 이용요금 결제가 끝난 센터는 쓸 수 없다 (고객 답 12-14, Center::isUsable)
     */
    public function canUseCenter(Center $center): bool
    {
        return $center->isUsable() && ($center->id === $this->center_id || $this->centerUsers()->where('center_id', $center->id)->exists());
    }

    // 회원이 트레이너를 차단한 행 (12 채팅 설정)
    public function blocks()
    {
        return $this->hasMany(Block::class);
    }
}
