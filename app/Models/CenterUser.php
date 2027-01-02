<?php

namespace App\Models;

use App\Enums\CheckInMethod;
use App\Enums\NotificationType;
use App\Enums\UserStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Services\AttendanceReward;
use App\Services\Notifier;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

// 센터 회원 명부. user_id 가 비면 앱 계정과 이어지지 않은 회원(대표 웹 연동필요)이다
class CenterUser extends BaseModel
{
    use HasFactory, SoftDeletes;

    // 만료 임박: 가장 늦게 끝나는 회원권, PT 이용권이 오늘부터 이 날 수 안에 끝난다
    const EXPIRING_DAYS = 7;

    // 휴면: 마지막 체크인(없으면 가입일)부터 이 날 수 이상 지났다
    const DORMANT_DAYS = 14;

    // 트레이너가 지금 센터 명부에 없거나 TrainerUser 로 이어지지 않은 회원을 다룰 때 (00 공통 규칙 담당 회원 확인)
    const NOT_MANAGED_MESSAGE = '담당 회원이 아닙니다.';

    // 같은 센터의 지우지 않은 명부 행끼리 휴대폰 번호가 겹칠 때 (대표 회원 추가, 수정, 관리자 명부 수정)
    const DUPLICATE_CONTACT_MESSAGE = '이미 등록된 연락처입니다.';

    // 연동 요청 문자는 같은 명부 행에 이 시간 안에 한 번만 보낸다 (정해야할것 11-M). 보낸 행은 캐시 키(getLinkRequestKey)로 남긴다
    const LINK_REQUEST_DECAY_SECONDS = 24 * 60 * 60;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function setContactAttribute($contact)
    {
        $this->attributes['contact'] = StringUtils::extractNumber($contact);
    }

    // 연락처를 바꾼 적 있는 명부는 이름이 같은 계정에만 잇는다 (띄어쓰기, 대소문자 무시). 본인이 철회하고 남긴 행은 보지 않는다
    public function isNameMismatch(string $accountName): bool
    {
        $normalize = fn (string $name) => mb_strtolower(preg_replace('/\s/u', '', $name));

        return $this->contact_changed_at !== null && $this->withdrawn_user_id === null && $normalize($this->name) !== $normalize($accountName);
    }

    public function getUserStatus(): string
    {
        if (!$this->hasAlive()) {
            return UserStatus::EXPIRED;
        }

        if (!$this->hasEndsAfterExpiring()) {
            return UserStatus::EXPIRING;
        }

        if ($this->getLastVisitedOn()->lte(self::getDormantDate())) {
            return UserStatus::DORMANT;
        }

        return UserStatus::ACTIVE;
    }

    public function scopeWhereUserStatus(Builder $query, string $status): void
    {
        $dormantDate = self::getDormantDate()->toDateString();

        match ($status) {
            UserStatus::EXPIRED => $query->whereAlive(false),
            UserStatus::EXPIRING => $query->whereAlive()->whereEndsAfterExpiring(false),
            UserStatus::DORMANT => $query->whereAlive()->whereEndsAfterExpiring()->whereLastVisitedOnOrBefore($dormantDate),
            UserStatus::ACTIVE => $query->whereAlive()->whereEndsAfterExpiring()
                ->whereNot(fn (Builder $notQuery) => $notQuery->whereLastVisitedOnOrBefore($dormantDate)),
        };
    }

    // 목록에서 회원마다 상태를 계산하는 쿼리를 따로 보내지 않게 getUserStatus 가 쓰는 값을 같이 읽는다
    public function scopeWithUserStatusValues(Builder $query): void
    {
        $query->withAliveValues()->withMax('checkIns as last_checked_in_on', 'checked_in_on');
    }

    // 만료, 만료 임박 판단에 쓰는 값 (hasAlive, hasEndsAfterExpiring). 휴면을 보지 않는 트레이너 기준 상태는 이것만 읽는다
    public function scopeWithAliveValues(Builder $query): void
    {
        $expiringDate = self::getExpiringDate()->toDateString();

        $query->withExists([
            'memberships as has_alive_membership' => fn (Builder $membershipQuery) => $membershipQuery->alive(),
            'ptTickets as has_alive_pt_ticket' => fn (Builder $ptTicketQuery) => $ptTicketQuery->alive(),
            'memberships as has_membership_ending_after_expiring' => fn (Builder $membershipQuery) => $membershipQuery->endsAfter($expiringDate),
            'ptTickets as has_pt_ticket_ending_after_expiring' => fn (Builder $ptTicketQuery) => $ptTicketQuery->endsAfter($expiringDate),
        ]);
    }

    /*
     * 대표 회원 표 한 행의 값 (11): 대표 기준 상태, 방문 수와 마지막 방문 시각(04 CheckIn), 지금 회원권, 지금 PT 이용권(담당 트레이너, 진행 횟수, 결제),
     * 이어진 회원 앱 계정(탈퇴한 계정 포함, 정해야할것 16-9)
     */
    public function scopeWithBoardValues(Builder $query): void
    {
        $query->withUserStatusValues()
            ->withCount('checkIns')
            ->withMax('checkIns as last_checked_in_at', 'checked_in_at')
            ->with([
                'currentMembership',
                // 결제의 is_refundable 이 결제한 예약 신청을 읽어 같이 불러온다 (PaymentResource)
                'currentPtTicket' => fn ($ptTicketQuery) => $ptTicketQuery->with(['trainer', 'payment.ptBooking'])->withUsedCount(),
                'user',
            ]);
    }

    /*
     * 같은 센터, 같은 휴대폰 번호의 지우지 않은 명부 행 가운데 지금 보이는 행을 잡는다. 센터 행보다 먼저 부른다 (잠그는 순서 명부 행, 센터).
     * 같은 번호 행이 두 개 생기지 않게 하는 순서의 첫 단계다. 센터 행을 잡은 뒤 findSameContactLocked 로 다시 읽는다
     * (대표 회원 추가, 수정, 관리자 명부 수정, 회원 센터 고르기)
     */
    public static function lockSameContact(int $centerId, string $contact): void
    {
        $sameContactIds = static::query()
            ->where('center_id', $centerId)
            ->where('contact', StringUtils::extractNumber($contact))
            ->pluck('id');

        static::query()->whereKey($sameContactIds)->orderBy('id')->lockForUpdate()->get();
    }

    /*
     * 센터 행을 잡은 뒤 같은 센터, 같은 번호의 지우지 않은 명부 행을 잠그는 조회로 다시 읽는다.
     * 같은 번호 행을 만들거나 그 번호로 바꾸는 요청은 모두 센터 행을 잡고 하므로, 센터 잠금을 기다리는 사이 다른 요청이 만든 행도 여기서 보인다.
     * 잠그지 않는 조회는 MySQL REPEATABLE READ 에서 트랜잭션의 첫 조회 때 스냅샷을 읽어 그 행을 놓친다 (단위 13 점검).
     * 00 잠그는 순서(명부 행, 센터)의 예외로 센터 행을 잡은 뒤 명부 행을 잠근다. 그 사이 생긴 행을 먼저 잡고 센터 행을 기다리는 그 회원의 다른 요청과
     * 교착할 수 있다 (MySQL 에서 확인하지 않았다)
     */
    public static function findSameContactLocked(int $centerId, string $contact): Collection
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('contact', StringUtils::extractNumber($contact))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    // 살아 있는 회원권이나 PT 이용권이 있다 ($exists false 면 없다)
    public function scopeWhereAlive(Builder $query, bool $exists = true): void
    {
        $condition = fn (Builder $aliveQuery) => $aliveQuery
            ->whereHas('memberships', fn (Builder $membershipQuery) => $membershipQuery->alive())
            ->orWhereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->alive());

        $exists ? $query->where($condition) : $query->whereNot($condition);
    }

    // 오늘 + 7일보다 늦게 끝나는 회원권이나 PT 이용권이 있다 ($exists false 면 없다)
    public function scopeWhereEndsAfterExpiring(Builder $query, bool $exists = true): void
    {
        $expiringDate = self::getExpiringDate()->toDateString();

        $condition = fn (Builder $endsAfterQuery) => $endsAfterQuery
            ->whereHas('memberships', fn (Builder $membershipQuery) => $membershipQuery->endsAfter($expiringDate))
            ->orWhereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->endsAfter($expiringDate));

        $exists ? $query->where($condition) : $query->whereNot($condition);
    }

    // 마지막 방문일: 출석이 있으면 그날, 없으면 가입일. 탈퇴 회원의 출석을 분리 보관한 뒤에는 명부에 남긴 last_visited_on 도 함께 본다
    public function scopeWhereLastVisitedOnOrBefore(Builder $query, string $date): void
    {
        $query->whereDoesntHave('checkIns', fn (Builder $checkInQuery) => $checkInQuery->where('checked_in_on', '>', $date))
            ->where(fn (Builder $retainedQuery) => $retainedQuery->whereNull($retainedQuery->qualifyColumn('last_visited_on'))
                ->orWhere($retainedQuery->qualifyColumn('last_visited_on'), '<=', $date))
            ->where(fn (Builder $visitedQuery) => $visitedQuery
                ->has('checkIns')
                ->orWhereNotNull($visitedQuery->qualifyColumn('last_visited_on'))
                ->orWhere($visitedQuery->qualifyColumn('joined_on'), '<=', $date));
    }

    public function getLastVisitedOn(): Carbon
    {
        $lastCheckedInOn = array_key_exists('last_checked_in_on', $this->attributes)
            ? $this->last_checked_in_on
            : $this->checkIns()->max('checked_in_on');
        $retainedOn = $this->last_visited_on ? Carbon::parse($this->last_visited_on)->toDateString() : null;
        $visitedOn = collect([$lastCheckedInOn ? Carbon::parse($lastCheckedInOn)->toDateString() : null, $retainedOn])->filter()->max();

        return Carbon::parse($visitedOn ?? $this->joined_on);
    }

    public function hasAlive(): bool
    {
        if (array_key_exists('has_alive_membership', $this->attributes)) {
            return $this->has_alive_membership || $this->has_alive_pt_ticket;
        }

        return $this->memberships()->alive()->exists() || $this->ptTickets()->alive()->exists();
    }

    public function hasEndsAfterExpiring(): bool
    {
        if (array_key_exists('has_membership_ending_after_expiring', $this->attributes)) {
            return $this->has_membership_ending_after_expiring || $this->has_pt_ticket_ending_after_expiring;
        }

        $expiringDate = self::getExpiringDate()->toDateString();

        return $this->memberships()->endsAfter($expiringDate)->exists()
            || $this->ptTickets()->endsAfter($expiringDate)->exists();
    }

    /*
     * 트레이너 기준 UserStatus (07 요청 상세 "이용중"). 그 트레이너와 이어진(TrainerUser) 회원은 연결의 상태와 같다.
     * 아직 이어지지 않은 회원(처음 신청한 회원)은 신규가 될 수 없어 만료, 만료 임박이 아니면 이용중이다.
     * 목록은 withUserStatusValues 와 그 트레이너의 trainerUsers(withHasCompletedLesson)를 실어 회원마다 쿼리를 보내지 않게 한다
     */
    public function getTrainerUserStatus(int $trainerId): string
    {
        $trainerUser = $this->relationLoaded('trainerUsers')
            ? $this->trainerUsers->firstWhere('trainer_id', $trainerId)
            : $this->trainerUsers()->where('trainer_id', $trainerId)->first();

        if ($trainerUser) {
            return $trainerUser->setRelation('centerUser', $this)->getUserStatus();
        }

        if (!$this->hasAlive()) {
            return UserStatus::EXPIRED;
        }

        return $this->hasEndsAfterExpiring() ? UserStatus::ACTIVE : UserStatus::EXPIRING;
    }

    /*
     * 이 센터에서 이 행과 같은 휴대폰 번호인 명부 행 id (이 행과 지운 행 포함).
     * 탈퇴 7일 뒤 다시 가입하면 같은 번호로 새 명부 행이 생겨서, 무료 체험은 행이 아니라 센터와 번호로 묶어 센다 (사용자 지시 11-22, 정해야할것 정책-4)
     */
    private function getSameContactIds(): \Illuminate\Support\Collection
    {
        return self::withTrashed()
            ->where('center_id', $this->center_id)
            ->where('contact', $this->contact)
            ->pluck('id');
    }

    /*
     * 무료 체험 이용권(지운 것 포함)이 있다. 무료 체험은 센터마다 같은 휴대폰 번호로 한 번이다 (정해야할것 00-14, 정책-4).
     * 회원이 승인된 무료 체험을 수업 24시간 전에 취소해 돌려준 이용권(PtTicket::scopeWhereReturned)은 세지 않아 다시 신청할 수 있다.
     * 늦게 취소한 무료 체험, 관리자가 취소한 무료 체험 수업, 대표가 등록한 체험권은 지웠어도 쓴 것으로 센다 (정해야할것 07-17)
     */
    public function hasTrialTicket(): bool
    {
        return PtTicket::withTrashed()
            ->whereIn('center_user_id', $this->getSameContactIds())
            ->where('type', PtProductType::TRIAL)
            ->whereNot(fn (Builder $returnedQuery) => $returnedQuery->whereReturned())
            ->exists();
    }

    // 무료 체험을 받았거나(지운 이용권 포함, 회원이 제때 취소해 돌려준 것은 빼고) 무료 체험 상품을 고른 대기 신청이 있다 (예약 옵션, 신청). 신청 뒤 상품을 지웠거나 숨겼어도 센다
    // 같은 센터의 같은 휴대폰 번호 명부 행을 모두 본다 (hasTrialTicket)
    public function hasUsedTrial(): bool
    {
        return $this->hasTrialTicket() || PtBooking::query()
            ->whereIn('center_user_id', $this->getSameContactIds())
            ->where('status', PtBookingStatus::PENDING)
            ->whereHas('ptProduct', fn (Builder $ptProductQuery) => $ptProductQuery->where('type', PtProductType::TRIAL))
            ->exists();
    }

    // 오늘 출석(입장)이 있는지. 회원앱 비콘 체크인은 오늘 출석이 없을 때만 운동 중에 비콘을 찾는다 (WorkoutController::today 의 is_checked_in)
    public function hasCheckedInToday(): bool
    {
        return $this->checkIns()->where('checked_in_on', today()->toDateString())->exists();
    }

    /*
     * 오늘 입장을 남긴다. 오늘 이미 입장했으면 null 이다. 비콘, QR, 회원권 확인은 부르는 쪽(CheckInController)이 먼저 한다.
     * 퇴장한 방문을 이어가지 않는다. 이어가기는 운동을 시작할 때만 한다 (resumeTodayCheckIn)
     * $beaconMinor, $beaconRssi: 비콘 체크인에서 감지한 비콘의 minor 와 신호 세기(dBm). 체크인 판단에는 쓰지 않고 남기기만 한다 (사용자 지시 12-15)
     */
    public function checkIn(string $method, ?int $beaconMinor = null, ?int $beaconRssi = null): ?CheckIn
    {
        $checkIn = DB::transaction(function () use ($method, $beaconMinor, $beaconRssi) {
            $user = User::query()->lockForUpdate()->findOrFail($this->user_id);

            static::query()->whereKey($this->id)->lockForUpdate()->first();

            // 잠금을 기다리는 사이 위치 동의를 철회했으면 비콘 값을 남기지 않는다
            if ($method === CheckInMethod::BEACON && $user->location_agreed_at === null) {
                return null;
            }

            if ($this->hasCheckedInToday()) {
                return null;
            }

            $now = now();

            $checkIn = CheckIn::query()->create([
                'center_id' => $this->center_id,
                'center_user_id' => $this->id,
                'method' => $method,
                'beacon_minor' => $beaconMinor,
                'beacon_rssi' => $beaconRssi,
                'checked_in_at' => $now->format('Y-m-d H:i:s'),
                'checked_out_at' => null,
                'is_auto_checked_out' => 0,
                'checked_in_on' => $now->toDateString(),
            ]);

            Notifier::send($this->trainers()->get(), NotificationType::CHECK_IN, $this->name, '체크인했어요', $checkIn);

            $checkIn->reward = AttendanceReward::grant($user, $this->center, $checkIn);

            return $checkIn;
        });

        // 하루 첫 출석이라 누적 XP 와 출석일이 바뀐다 (회원 성장, 홈 출석과 칭호 요약)
        if ($checkIn) {
            $this->user->refreshGrowth();
        }

        return $checkIn;
    }

    /*
     * 운동을 시작할 때 오늘 출석이 실제로 퇴장한 지 30분 안이면 퇴장을 지워 그 방문을 이어간다 (CheckIn::canResume, 사용자 결정 12-15).
     * 운동을 끝내고 잠깐 나갔다 와서 다시 시작한 운동은 끝낼 때 퇴장이 다시 남는다.
     * 명부 행을 잡은 트랜잭션 안에서 부른다 (WorkoutController::store)
     */
    public function resumeTodayCheckIn(): void
    {
        $checkIn = $this->checkIns()->where('checked_in_on', today()->toDateString())->first();

        if ($checkIn?->canResume()) {
            $checkIn->update(['checked_out_at' => null]);
        }
    }

    /*
     * 회원이 끝낸 운동의 종료 시각을 그 운동을 시작한 날 출석의 실제 퇴장으로 남긴다 (CheckIn::canCheckOutAfter, 사용자 결정 12-15). 남긴 출석, 남기지 않았으면 null 이다.
     * 운동 기록 저장, 루틴의 마지막 세트, 운동 종료로 회원이 끝낸 운동만 부른다. 다른 루틴을 시작하거나 트레이너가 세트를 빼서 끝난 운동은 부르지 않는다.
     * 운동 행을 잡은 트랜잭션이 끝난 뒤 부른다. 체크인, 운동 시작처럼 명부 행을 먼저 잡아서 서로 기다리다 멈추지 않게 한다
     */
    public function checkOutAfterWorkout(Workout $workout): ?CheckIn
    {
        return DB::transaction(function () use ($workout) {
            // 같은 회원의 체크인, 운동 시작(이어가기)과 줄을 서게 명부 행을 잡는다
            static::query()->whereKey($this->id)->lockForUpdate()->first();

            $checkIn = $this->checkIns()
                ->where('checked_in_on', Carbon::parse($workout->started_at)->toDateString())
                ->lockForUpdate()
                ->first();

            if ($checkIn === null || !$checkIn->canCheckOutAfter($workout)) {
                return null;
            }

            $checkIn->update(['checked_out_at' => Carbon::parse($workout->ended_at)->format('Y-m-d H:i:s'), 'is_auto_checked_out' => 0]);

            return $checkIn;
        });
    }

    /*
     * 그 시각에 회원 앱 계정과 이어져 있던 센터 명부 행 수 (03 대시보드 KPI 앱 이용중 회원, 정해야할것 03-A).
     * user_id 가 있고 그 시각까지 이어졌고(linked_at), 명부 행과 회원 계정이 그 시각에 지워지지 않았다 (지운 시각이 없거나 그 시각 뒤).
     * 지난 시각의 값도 다시 셀 수 있게 지운 행과 탈퇴한 계정을 같이 읽는다 (user 관계가 withTrashed 다).
     * 지금 센터를 다른 센터로 바꾼 회원의 이 센터 행도 센다 (바꾼 시각이 남지 않는다)
     */
    public static function countLinkedAt(int $centerId, Carbon $at): int
    {
        return static::query()->whereLinkedAt($at)->where('center_id', $centerId)->count();
    }

    public function scopeWhereLinkedAt(Builder $query, Carbon $at): void
    {
        $time = $at->format('Y-m-d H:i:s');
        $notDeletedAt = fn (Builder $deletedQuery) => $deletedQuery
            ->whereNull($deletedQuery->qualifyColumn('deleted_at'))
            ->orWhere($deletedQuery->qualifyColumn('deleted_at'), '>', $time);

        $query->withTrashed()
            ->whereNotNull($query->qualifyColumn('user_id'))
            ->where($query->qualifyColumn('linked_at'), '<=', $time)
            ->where($notDeletedAt)
            ->whereHas('user', fn (Builder $userQuery) => $userQuery->where($notDeletedAt));
    }

    // 연동 요청 문자를 보낸 명부 행의 캐시 키 (대표 웹 일괄 연동)
    public static function getLinkRequestKey(int $centerUserId): string
    {
        return "center-user-link:{$centerUserId}";
    }

    public static function getExpiringDate(): Carbon
    {
        return today()->addDays(self::EXPIRING_DAYS);
    }

    public static function getDormantDate(): Carbon
    {
        return today()->subDays(self::DORMANT_DAYS);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }

    public function ptTickets()
    {
        return $this->hasMany(PtTicket::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function lessons()
    {
        return $this->hasMany(Lesson::class);
    }

    // 끝나지 않은 수업(예정, 진행 중)이 있는 회원은 대표, 관리자 모두 지우지 않는다 (정해야할것 11-L). 지운 회원의 예정 수업은 트레이너 일정에 남고 수업 30분 전 알림도 간다
    const UNFINISHED_LESSON_MESSAGE = '예정된 수업이 있는 회원은 삭제할 수 없습니다.';

    public function hasUnfinishedLesson(): bool
    {
        return $this->lessons()->unfinished()->exists();
    }

    public function checkIns()
    {
        return $this->hasMany(CheckIn::class);
    }

    public function trainerUsers()
    {
        return $this->hasMany(TrainerUser::class);
    }

    // 트레이너가 이 회원에게 쓴 루틴 (09)
    public function routines()
    {
        return $this->hasMany(Routine::class);
    }

    // 이 명부 행으로 한 PT 예약 신청 (07)
    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    // 이 명부 행으로 한 상담 신청 (05)
    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }

    // 이 명부 행으로 쓴 리뷰 (06)
    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    // 이 회원이 루틴을 따라 한 운동 기록 (09)
    public function workouts()
    {
        return $this->hasMany(Workout::class);
    }

    // 이 명부 행으로 연 대화 (12 회원과 트레이너, 대표와 회원 대화)
    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    // 이 명부 행으로 접수한 문의 (14)
    public function inquiries()
    {
        return $this->hasMany(Inquiry::class);
    }

    public function trainers()
    {
        return $this->belongsToMany(Trainer::class, 'trainer_users', 'center_user_id', 'trainer_id')
            ->withTimestamps();
    }

    // 지금 회원권: 환불하지 않았고 시작한 회원권 중 종료일이 가장 늦은 것. 기간 안인 것이 있으면 그것이고, 모두 끝났으면 가장 최근에 끝난 것이다. 시작 전인 것만 있으면 null
    public function currentMembership()
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['ended_on' => 'max', 'id' => 'max'],
            fn (Builder $membershipQuery) => $membershipQuery
                ->whereNull($membershipQuery->qualifyColumn('refunded_at'))
                ->where($membershipQuery->qualifyColumn('started_on'), '<=', today()->toDateString()),
        );
    }

    // 지금 PT 이용권: 살아 있는 이용권 중 만료일이 가장 이른 것. 없으면 null
    public function currentPtTicket()
    {
        return $this->hasOne(PtTicket::class)->ofMany(
            ['expired_on' => 'min', 'id' => 'min'],
            fn (Builder $ptTicketQuery) => $ptTicketQuery->alive(),
        );
    }
}
