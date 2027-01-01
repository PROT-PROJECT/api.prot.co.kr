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

class CenterUser extends BaseModel
{
    use HasFactory, SoftDeletes;

    const EXPIRING_DAYS = 7;

    const DORMANT_DAYS = 14;

    const NOT_MANAGED_MESSAGE = '담당 회원이 아닙니다.';

    const DUPLICATE_CONTACT_MESSAGE = '이미 등록된 연락처입니다.';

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

    public function scopeWithUserStatusValues(Builder $query): void
    {
        $query->withAliveValues()->withMax('checkIns as last_checked_in_on', 'checked_in_on');
    }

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

    public function scopeWithBoardValues(Builder $query): void
    {
        $query->withUserStatusValues()
            ->withCount('checkIns')
            ->withMax('checkIns as last_checked_in_at', 'checked_in_at')
            ->with([
                'currentMembership',
                'currentPtTicket' => fn ($ptTicketQuery) => $ptTicketQuery->with(['trainer', 'payment.ptBooking'])->withUsedCount(),
                'user',
            ]);
    }

    public static function lockSameContact(int $centerId, string $contact): void
    {
        $sameContactIds = static::query()
            ->where('center_id', $centerId)
            ->where('contact', StringUtils::extractNumber($contact))
            ->pluck('id');

        static::query()->whereKey($sameContactIds)->orderBy('id')->lockForUpdate()->get();
    }

    public static function findSameContactLocked(int $centerId, string $contact): Collection
    {
        return static::query()
            ->where('center_id', $centerId)
            ->where('contact', StringUtils::extractNumber($contact))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function scopeWhereAlive(Builder $query, bool $exists = true): void
    {
        $condition = fn (Builder $aliveQuery) => $aliveQuery
            ->whereHas('memberships', fn (Builder $membershipQuery) => $membershipQuery->alive())
            ->orWhereHas('ptTickets', fn (Builder $ptTicketQuery) => $ptTicketQuery->alive());

        $exists ? $query->where($condition) : $query->whereNot($condition);
    }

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

    private function getSameContactIds(): \Illuminate\Support\Collection
    {
        return self::withTrashed()
            ->where('center_id', $this->center_id)
            ->where('contact', $this->contact)
            ->pluck('id');
    }

    public function hasTrialTicket(): bool
    {
        return PtTicket::withTrashed()
            ->whereIn('center_user_id', $this->getSameContactIds())
            ->where('type', PtProductType::TRIAL)
            ->whereNot(fn (Builder $returnedQuery) => $returnedQuery->whereReturned())
            ->exists();
    }

    public function hasUsedTrial(): bool
    {
        return $this->hasTrialTicket() || PtBooking::query()
            ->whereIn('center_user_id', $this->getSameContactIds())
            ->where('status', PtBookingStatus::PENDING)
            ->whereHas('ptProduct', fn (Builder $ptProductQuery) => $ptProductQuery->where('type', PtProductType::TRIAL))
            ->exists();
    }

    public function hasCheckedInToday(): bool
    {
        return $this->checkIns()->where('checked_in_on', today()->toDateString())->exists();
    }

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

        if ($checkIn) {
            $this->user->refreshGrowth();
        }

        return $checkIn;
    }

    public function resumeTodayCheckIn(): void
    {
        $checkIn = $this->checkIns()->where('checked_in_on', today()->toDateString())->first();

        if ($checkIn?->canResume()) {
            $checkIn->update(['checked_out_at' => null]);
        }
    }

    public function checkOutAfterWorkout(Workout $workout): ?CheckIn
    {
        return DB::transaction(function () use ($workout) {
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

    public function routines()
    {
        return $this->hasMany(Routine::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    public function consultations()
    {
        return $this->hasMany(Consultation::class);
    }

    public function reviews()
    {
        return $this->hasMany(Review::class);
    }

    public function workouts()
    {
        return $this->hasMany(Workout::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function inquiries()
    {
        return $this->hasMany(Inquiry::class);
    }

    public function trainers()
    {
        return $this->belongsToMany(Trainer::class, 'trainer_users', 'center_user_id', 'trainer_id')
            ->withTimestamps();
    }

    public function currentMembership()
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['ended_on' => 'max', 'id' => 'max'],
            fn (Builder $membershipQuery) => $membershipQuery
                ->whereNull($membershipQuery->qualifyColumn('refunded_at'))
                ->where($membershipQuery->qualifyColumn('started_on'), '<=', today()->toDateString()),
        );
    }

    public function currentPtTicket()
    {
        return $this->hasOne(PtTicket::class)->ofMany(
            ['expired_on' => 'min', 'id' => 'min'],
            fn (Builder $ptTicketQuery) => $ptTicketQuery->alive(),
        );
    }
}
