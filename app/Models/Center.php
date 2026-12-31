<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use App\Enums\CenterHourType;
use App\Enums\PtCancelPolicy;
use App\Traits\CreatesWithUniqueCode;
use App\Traits\UseMedia;
use App\Utils\Environment;
use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

class Center extends BaseModel implements HasMedia
{
    use HasFactory, SoftDeletes, UseMedia, CreatesWithUniqueCode;

    protected $collection = 'logo_img';

    protected $guarded = ['id'];

    protected $casts = [
        'scheduled_cancel_rule' => 'array',
        'trainer_invite_expires_at' => 'datetime',
    ];

    protected $attributes = [
        'booking_cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
    ];

    const ALREADY_REGISTERED_MESSAGE = '이미 등록된 센터입니다.';

    /** 같은 사업자번호와 주소(띄어쓰기 무시)의 헬스장이 있는지. 사업자번호만 같은 것은 지점일 수 있어 막지 않는다 */
    public static function isAlreadyRegistered(string $businessNumber, string $address): bool
    {
        return static::query()->whereHas('owner', fn ($owner) => $owner->withoutTrashed())->where('business_number', $businessNumber)
            ->whereRaw("replace(address, ' ', '') = ?", [str_replace(' ', '', $address)])->exists();
    }

    const BOOKING_CANCEL_HOURS_OPTIONS = [1, 2, 3, 6, 12, 24, 48];

    // 트레이너 초대 코드의 유효 기간(일). 발급할 때 시작하고, 복사하거나 다시 공유해도 늘지 않는다
    const TRAINER_INVITE_DAYS = 7;

    const TRAINER_INVITE_EXPIRED_MESSAGE = '초대 코드가 만료됐어요. 헬스장 대표에게 새 코드를 요청해 주세요.';

    /** 초대 코드의 만료 시각. 발급한 적이 없는 센터는 만든 날부터 센다 */
    public function getTrainerInviteExpiresAt(): ?Carbon
    {
        return $this->trainer_invite_expires_at ?? $this->created_at?->copy()->addDays(self::TRAINER_INVITE_DAYS);
    }

    // 트레이너가 넣은 초대 코드의 센터. 초대 코드를 발급하기 전의 센터는 헬스장 코드로 받는다
    public static function findByTrainerInviteCode(string $code): ?self
    {
        return static::query()->where('trainer_invite_code', $code)->first()
            ?? static::query()->whereNull('trainer_invite_code')->where('code', $code)->first();
    }

    // 새 코드를 발급해 더는 받지 않는 코드인지 (만료 안내를 보낸다)
    public static function isReplacedTrainerInviteCode(string $code): bool
    {
        return static::query()->where('trainer_invite_previous_code', $code)
            ->orWhere(fn ($query) => $query->whereNotNull('trainer_invite_code')->where('code', $code))
            ->exists();
    }

    /** 새 초대 코드를 발급한다. 이전 코드는 바로 만료된다 */
    public function issueTrainerInviteCode(): void
    {
        $this->update([
            'trainer_invite_previous_code' => $this->trainer_invite_code,
            'trainer_invite_code' => static::generateCode(),
            'trainer_invite_expires_at' => now()->addDays(self::TRAINER_INVITE_DAYS),
        ]);
    }

    public function isTrainerInviteExpired(): bool
    {
        $expiresAt = $this->getTrainerInviteExpiresAt();

        return $expiresAt !== null && $expiresAt->isPast();
    }

    public function hasBookingCancelPolicy(string $cancelPolicy, ?int $cancelHours): bool
    {
        $rule = $this->getCancelRule();

        return $rule['booking_cancel_policy'] === $cancelPolicy && $rule['booking_cancel_hours'] === $cancelHours;
    }

    // 오늘 결제하는 이용권에 적용하는 취소 규정. 시행일이 된 예정 규정이 있으면 그 값이다
    public function getCancelRule(): array
    {
        $scheduled = $this->scheduled_cancel_rule;

        if ($scheduled !== null && $scheduled['effective_on'] <= today()->toDateString()) {
            return Arr::except($scheduled, 'effective_on');
        }

        return [
            'booking_cancel_policy' => $this->booking_cancel_policy,
            'booking_cancel_hours' => $this->booking_cancel_hours,
            'is_booking_restorable' => (int) ($this->is_booking_restorable ?? 1),
        ];
    }

    // 아직 시행일이 안 된 규정
    public function getPendingCancelRule(): ?array
    {
        $scheduled = $this->scheduled_cancel_rule;

        return $scheduled !== null && $scheduled['effective_on'] > today()->toDateString() ? $scheduled : null;
    }

    const NOT_SELECTED_MESSAGE = '선택한 헬스장이 없습니다.';
    const PROCESSING_AGREEMENT_MESSAGE = '개인정보 처리위탁 합의가 끝나기 전이라 회원을 등록할 수 없어요. 프로티 고객센터에 문의해 주세요.';
    const MEMBER_PROCESSING_AGREEMENT_MESSAGE = '아직 회원 등록을 받지 않는 헬스장이에요. 헬스장에 문의해 주세요.';

    // 새 지점은 관리자가 처리위탁 합의 완료로 표시하기 전까지 회원을 등록하지 않는다
    public function canRegisterMembers(): bool
    {
        return !$this->processing_agreement_required || $this->processing_agreed_at !== null;
    }

    const UNUSABLE_MESSAGE = '지금 이용할 수 없는 헬스장입니다.';

    const REQUEST_HEADER = 'X-Center-Id';

    const EARTH_RADIUS_KM = 6371;

    public ?float $distance = null;

    const CHECK_IN_CODE_LENGTH = 32;

    protected static function booted(): void
    {
        static::creating(function (Center $center) {
            if ($center->check_in_code === null) {
                $center->check_in_code = static::generateCheckInCode();
            }
        });

        static::created(function (Center $center) {
            $center->createDefaultHours();
            CenterSubscription::createFor($center);
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('logo_img')->singleFile();
        $this->addOptimizedMediaCollection('photo_imgs');
    }

    public function logoImg()
    {
        $this->collection = 'logo_img';
        return $this;
    }

    public function photoImgs()
    {
        $this->collection = 'photo_imgs';
        return $this;
    }

    public static function generateCode(): string
    {
        // 헬스장 코드와 초대 코드는 서로 겹치지 않는다 (트레이너가 넣은 값이 한 센터만 가리키게)
        return StringUtils::uniqueCode(fn (string $code) => static::withTrashed()->where(fn ($query) => $query->where('code', $code)->orWhere('trainer_invite_code', $code))->exists());
    }

    public static function generateCheckInCode(): string
    {
        return Str::random(static::CHECK_IN_CODE_LENGTH);
    }

    public static function createWithCode(array $attributes): static
    {
        return static::createWithUniqueCode('code', fn () => static::generateCode(), $attributes);
    }

    public function createDefaultHours(): void
    {
        $rows = collect(CenterHourType::getValues())
            ->flatMap(fn ($type) => collect(CenterHour::DEFAULT_HOURS)->map(fn ($hour) => [...$hour, 'type' => $type]));

        $this->hours()->createMany($rows->all());
    }

    public function scopeNearest(Builder $query, float $latitude, float $longitude): void
    {
        $latitudeColumn = $query->qualifyColumn('latitude');
        $longitudeColumn = $query->qualifyColumn('longitude');
        $longitudeScale = cos(deg2rad($latitude));

        $query->orderByRaw("({$latitudeColumn} is null or {$longitudeColumn} is null)")
            ->orderByRaw(
                "({$latitudeColumn} - ?) * ({$latitudeColumn} - ?) + ({$longitudeColumn} - ?) * ? * ({$longitudeColumn} - ?) * ?",
                [$latitude, $latitude, $longitude, $longitudeScale, $longitude, $longitudeScale]
            )
            ->orderBy($query->qualifyColumn('name'))
            ->orderBy($query->qualifyColumn('id'));
    }

    public function distanceFrom(?float $latitude, ?float $longitude): ?float
    {
        if ($latitude === null || $longitude === null || $this->latitude === null || $this->longitude === null) {
            return null;
        }

        $latitudeDelta = deg2rad($this->latitude - $latitude);
        $longitudeDelta = deg2rad($this->longitude - $longitude);

        $haversine = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($this->latitude)) * sin($longitudeDelta / 2) ** 2;

        return round(2 * self::EARTH_RADIUS_KM * asin(min(1, sqrt($haversine))), 1);
    }

    public function setContactAttribute($contact)
    {
        $this->attributes['contact'] = StringUtils::extractNumber($contact);
    }

    public function isUsable(): bool
    {
        return $this->subscription->isUsable();
    }

    public function scopeWhereUsable(Builder $query): void
    {
        $query->whereHas('subscription', fn (Builder $subscriptionQuery) => $subscriptionQuery->whereUsable());
    }

    public function subscription()
    {
        return $this->hasOne(CenterSubscription::class);
    }

    public function owner()
    {
        return $this->belongsTo(Owner::class)->withTrashed();
    }

    public function hours()
    {
        return $this->hasMany(CenterHour::class);
    }

    public function operationHours()
    {
        return $this->hasMany(CenterHour::class)->where('type', CenterHourType::OPERATION);
    }

    public function consultationHours()
    {
        return $this->hasMany(CenterHour::class)->where('type', CenterHourType::CONSULTATION);
    }

    public function todayOperationHour()
    {
        return $this->hasOne(CenterHour::class)
            ->where('type', CenterHourType::OPERATION)
            ->where('day', Holiday::getWeekdayOf(today()));
    }

    public function facilities()
    {
        return $this->hasMany(CenterFacility::class)->ordered();
    }

    public function centerTrainers()
    {
        return $this->hasMany(CenterTrainer::class);
    }

    public function trainers()
    {
        return $this->belongsToMany(Trainer::class, 'center_trainers', 'center_id', 'trainer_id')
            ->withPivot('status', 'joined_on')
            ->withTimestamps();
    }

    public function centerUsers()
    {
        return $this->hasMany(CenterUser::class);
    }

    public function membershipProducts()
    {
        return $this->hasMany(MembershipProduct::class);
    }

    public function ptProducts()
    {
        return $this->hasMany(PtProduct::class);
    }

    public function exercises()
    {
        return $this->belongsToMany(Exercise::class, 'center_exercises', 'center_id', 'exercise_id')->withTimestamps();
    }

    public function addExercises(Collection $exerciseIds): void
    {
        $now = now();

        DB::table('center_exercises')->insertOrIgnore(
            $exerciseIds->map(fn ($exerciseId) => (int) $exerciseId)->unique()->map(fn (int $exerciseId) => [
                'center_id' => $this->id,
                'exercise_id' => $exerciseId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->values()->all()
        );
    }

    public function tossKey()
    {
        return $this->hasOne(CenterTossKey::class);
    }

    public function checkIns()
    {
        return $this->hasMany(CheckIn::class);
    }

    public function availabilities()
    {
        return $this->hasMany(Availability::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function notices()
    {
        return $this->hasMany(Notice::class);
    }

    public function inquiries()
    {
        return $this->hasMany(Inquiry::class);
    }

    public function receivesAppPayment(): bool
    {
        return !Environment::isProd() || $this->tossKey !== null;
    }

    public function isPointEnabled(): bool
    {
        return (int) $this->is_point_enabled === 1;
    }

    public function canEnablePoint(): bool
    {
        return $this->receivesAppPayment();
    }

    public function getPaymentTossKeyId(): ?int
    {
        return Environment::isProd() ? $this->tossKey->id : null;
    }

    public function hasBeacon(): bool
    {
        return $this->beacon_uuid !== null;
    }

    public function getBeaconRejectedMessage(string $beaconUuid, ?int $beaconMajor): ?string
    {
        if (!$this->hasBeacon()) {
            return '지금 헬스장에 체크인 비콘이 없습니다.';
        }

        $isSameUuid = Str::upper($beaconUuid) === Str::upper($this->beacon_uuid);
        $isSameMajor = $this->beacon_major === null || ($beaconMajor !== null && $beaconMajor === (int) $this->beacon_major);

        if (!$isSameUuid || !$isSameMajor) {
            return '지금 헬스장의 비콘이 아닙니다.';
        }

        return null;
    }

    public static function isBeaconTaken(?string $beaconUuid, ?int $beaconMajor, int $exceptCenterId): bool
    {
        if ($beaconUuid === null) {
            return false;
        }

        return static::withTrashed()
            ->whereKeyNot($exceptCenterId)
            ->where('beacon_uuid', $beaconUuid)
            ->when(
                $beaconMajor !== null,
                fn (Builder $query) => $query->where(fn (Builder $majorQuery) => $majorQuery->whereNull('beacon_major')->orWhere('beacon_major', $beaconMajor)),
            )
            ->exists();
    }
}
