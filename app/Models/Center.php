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

    // 이용요금을 결제하지 않아 쓸 수 없는 센터 (isUsable). 회원과 트레이너가 이 센터를 고르거나 문의, 메시지, 예약 변경을 할 때
    const UNUSABLE_MESSAGE = '지금 이용할 수 없는 헬스장입니다.';

    // 화면이 보고 있는 센터 id 를 싣는 요청 헤더. 회원, 트레이너, 대표 API 는 이 센터로 일한다 (00 공통 규칙 지금 센터, HasCurrentCenter)
    const REQUEST_HEADER = 'X-Center-Id';

    // 하버사인 식의 지구 반지름(km)
    const EARTH_RADIUS_KM = 6371;

    // 요청 위치에서 이 센터까지 거리(km). 응답에만 쓰는 값이라 컬럼이 아닌 속성으로 두고 컨트롤러가 distanceFrom 으로 채운다
    public ?float $distance = null;

    // 체크인 QR 코드 값의 길이. 찍은 사진을 보고 다른 값을 맞히지 못하게 길게 둔다
    const CHECK_IN_CODE_LENGTH = 32;

    // 센터를 만들면 운영 시간과 상담 시간을 처음 값으로 같이 만든다. 시간 줄이 없는 센터가 생기지 않게 가입, 시더, 팩토리 모두 여기를 거친다
    // 체크인 QR 코드도 만들 때 정한다 (비콘이 없는 센터의 QR 체크인, 사용자 지시 11-30, 12-11)
    // 이용요금 구독 행도 같이 만든다 (센터마다 한 행, 고객 답 12-14)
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

    // 겹치지 않는 헬스장 가입 코드. 지운 센터의 코드도 다시 주지 않는다
    public static function generateCode(): string
    {
        // 헬스장 코드와 초대 코드는 서로 겹치지 않는다 (트레이너가 넣은 값이 한 센터만 가리키게)
        return StringUtils::uniqueCode(fn (string $code) => static::withTrashed()->where(fn ($query) => $query->where('code', $code)->orWhere('trainer_invite_code', $code))->exists());
    }

    // 체크인 QR 코드 값. 센터 체크인 QR 이 담는 주소(/check-in?check_in_code=)에 들어가서 주소에 그대로 쓸 수 있는 영문, 숫자로 만든다
    // 32자 무작위 값이라 겹칠 일이 거의 없고, 겹치면 unique 인덱스가 막는다
    public static function generateCheckInCode(): string
    {
        return Str::random(static::CHECK_IN_CODE_LENGTH);
    }

    // 센터를 만든다. 헬스장 가입 코드는 여기서 정한다 (동시 가입이 같은 코드를 골라도 새 코드로 다시 만든다)
    public static function createWithCode(array $attributes): static
    {
        return static::createWithUniqueCode('code', fn () => static::generateCode(), $attributes);
    }

    // OPERATION, CONSULTATION 마다 CenterHour::DEFAULT_HOURS 8줄
    public function createDefaultHours(): void
    {
        $rows = collect(CenterHourType::getValues())
            ->flatMap(fn ($type) => collect(CenterHour::DEFAULT_HOURS)->map(fn ($hour) => [...$hour, 'type' => $type]));

        $this->hours()->createMany($rows->all());
    }

    /*
     * 요청 위치에서 가까운 순. 좌표가 없는 센터는 뒤로 보내고, 같으면 이름순이다.
     * (위도 차)^2 + (경도 차 x cos(요청 위도))^2 로 견주고 cos 는 PHP 에서 구해 넣는다. SQL 에 삼각함수를 쓰지 않아 테스트 DB(SQLite)에서도 돈다
     */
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

    // 요청 위치에서 이 센터까지 거리(km, 소수 첫째 자리). 위치나 센터 좌표가 없으면 null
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

    /*
     * 회원, 트레이너, 대표가 지금 이 센터를 쓸 수 있는지. 프로티에 내는 이용요금을 결제한 기간이거나 결제 없이 이용하는 센터다 (CenterSubscription::isUsable).
     * 회원과 트레이너는 쓸 수 없는 센터를 지금 센터로 두지 못하고(canUseCenter), 대표는 요금 결제만 할 수 있다 (UsableCenterMiddleware)
     */
    public function isUsable(): bool
    {
        return $this->subscription->isUsable();
    }

    // 지금 쓸 수 있는 센터 (isUsable 과 같은 기준)
    public function scopeWhereUsable(Builder $query): void
    {
        $query->whereHas('subscription', fn (Builder $subscriptionQuery) => $subscriptionQuery->whereUsable());
    }

    // 프로티에 내는 이용요금의 구독 (센터마다 한 행)
    public function subscription()
    {
        return $this->hasOne(CenterSubscription::class);
    }

    // 센터를 가진 대표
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

    /*
     * 오늘 운영 시간 줄. 오늘이 공휴일이면 HOLIDAY 줄, 아니면 오늘 요일 줄이다 (00 공통 규칙 공휴일).
     * with 로 실으면 공휴일 확인이 목록 전체에 한 번만 돈다
     */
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

    // 센터 보유 기구. 운동 라이브러리에서 이 센터가 가진 운동이고 트레이너앱 운동추가에 보인다 (center_exercises, 정해야할것 09-A)
    public function exercises()
    {
        return $this->belongsToMany(Exercise::class, 'center_exercises', 'center_id', 'exercise_id')->withTimestamps();
    }

    /*
     * 보유 기구에 운동을 더한다 (트레이너 기구 라이브러리에서 가져오기, 대표 보유 기구 탭). 이미 있는 운동은 그대로 둔다.
     * 같은 운동을 두 트레이너가 같이 가져와도 오류 없이 한 행만 남게 겹치는 행은 넣지 않는다 (center_id, exercise_id 유니크). 지운 운동인지는 부르는 쪽이 먼저 본다
     */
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

    // 대표가 등록한 토스페이먼츠 키 (지우지 않은 행 하나). 운영서버는 없으면 회원앱에서 결제를 받지 않는다 (receivesAppPayment, CenterTossKey)
    public function tossKey()
    {
        return $this->hasOne(CenterTossKey::class);
    }

    public function checkIns()
    {
        return $this->hasMany(CheckIn::class);
    }

    // 이 센터에서 연 트레이너 가능시간 (07)
    public function availabilities()
    {
        return $this->hasMany(Availability::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    // 이 센터에 들어온 상담 신청 (05)
    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }

    // 이 센터에서 연 대화 (12). 대표 쪽 대화는 이 센터의 대표가 쓴다
    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    // 이 센터의 공지, 이벤트 (13)
    public function notices()
    {
        return $this->hasMany(Notice::class);
    }

    // 이 센터가 받은 회원 문의 (14)
    public function inquiries()
    {
        return $this->hasMany(Inquiry::class);
    }

    /*
     * 회원앱에서 값을 받는 PT 상품을 토스페이먼츠로 결제받는지 (PtProduct::requiresAppPayment).
     * 운영서버는 대표가 토스페이먼츠 키를 등록한 센터만 받고, 키가 없는 센터는 결제 없이 신청받아 값은 센터에서 받는다 (사용자 결정 12-11).
     * 로컬과 개발서버는 센터 키와 상관없이 모든 센터가 .env 의 토스 테스트 키로 받는다 (사용자 지시 12-11)
     */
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

    // 체크인 비콘이 있는 센터인지. 비콘 UUID 가 있어야 비콘으로 체크인한다 (정해야할것 04-G, 사용자 지시 11-30)
    public function hasBeacon(): bool
    {
        return $this->beacon_uuid !== null;
    }

    /*
     * 회원앱이 감지한 비콘이 이 센터 비콘이 아닌 까닭. 이 센터 비콘이면 null
     * UUID 는 기기마다 대소문자가 달라 대소문자를 무시한다. 비콘 번호(major)를 넣은 센터는 번호까지 같아야 하고, 비운 센터는 그 UUID 비콘이면 모두 받는다
     * minor 는 보지 않는다 (한 센터에 비콘 여러 대)
     */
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

    /*
     * 다른 센터(지운 센터 포함)와 체크인 비콘이 겹치는지. 겹치면 한 비콘으로 두 센터에 체크인된다
     * UUID 가 같고 비콘 번호가 같거나 한쪽이 번호를 비웠으면(그 UUID 비콘 모두) 겹친다. 같은 제조사 기본 UUID 를 쓰는 센터는 번호로 나눠야 한다
     * beaconUuid 는 대문자로 바꾼 값이다
     */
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
