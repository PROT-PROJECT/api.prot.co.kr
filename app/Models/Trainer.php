<?php

namespace App\Models;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\SatisfactionKeyword;
use App\Traits\CreatesWithUniqueCode;
use App\Traits\ErasesPersonalInfo;
use App\Traits\HasCurrentCenter;
use App\Traits\JoinsByContact;
use App\Traits\ReceivesNotifications;
use App\Traits\RecordsConsents;
use App\Traits\SuspendsAccount;
use App\Traits\UseMedia;
use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;
use Tymon\JWTAuth\Contracts\JWTSubject;

class Trainer extends Authenticatable implements HasMedia, JWTSubject
{
    use HasFactory, UseMedia, SoftDeletes, CreatesWithUniqueCode, JoinsByContact, ReceivesNotifications, HasCurrentCenter, ErasesPersonalInfo, SuspendsAccount, RecordsConsents;

    const SUSPENDED_TRAINER_MESSAGE = '이용이 정지된 트레이너는 담당으로 선택할 수 없습니다.';

    protected $guarded = ["id"];

    protected $collection = 'img';

    const TOP_KEYWORD_COUNT = 3;

    public ?array $nextSlots = null;

    public ?array $topKeywords = null;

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

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('img')->singleFile();
    }

    public function img()
    {
        $this->collection = 'img';
        return $this;
    }

    public static function generateTrainerCode(): string
    {
        return StringUtils::uniqueCode(fn (string $code) => static::withTrashed()->where('trainer_code', $code)->exists());
    }

    public static function createWithTrainerCode(array $attributes): static
    {
        return static::createWithUniqueCode('trainer_code', fn () => static::generateTrainerCode(), $attributes);
    }

    public function canUseCenter(Center $center): bool
    {
        return $center->isUsable() && CenterTrainer::query()->whereWorking($center->id, $this->id)->exists();
    }

    public function scopeWhereActiveIn(Builder $query, int $centerId): void
    {
        $query->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
            ->where('center_id', $centerId)
            ->where('status', CenterTrainerStatus::ACTIVE));
    }

    public function scopeWhereLinkedTo(Builder $query, CenterUser $centerUser): void
    {
        $query->whereHas('trainerUsers', fn (Builder $trainerUserQuery) => $trainerUserQuery->where('center_user_id', $centerUser->id))
            ->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
                ->where('center_id', $centerUser->center_id)
                ->where('status', '!=', CenterTrainerStatus::RESIGNED));
    }

    public function scopeWithSatisfiedUserCount(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $query->selectSub(Lesson::satisfiedUserCountQuery()->whereColumn('lessons.trainer_id', $query->qualifyColumn('id')), 'satisfied_user_count');
    }

    public function loadSatisfiedUserCount(): static
    {
        $this->setAttribute('satisfied_user_count', $this->getSatisfiedUserCount());

        return $this;
    }

    public function getSatisfiedUserCount(): int
    {
        return (int) Lesson::satisfiedUserCountQuery()->where('lessons.trainer_id', $this->id)->value('satisfied_user_count');
    }

    public function getKeywordCounts(): array
    {
        $userCounts = Lesson::satisfiedUserCountQuery()
            ->join('lesson_keywords', 'lesson_keywords.lesson_id', '=', 'lessons.id')
            ->where('lessons.trainer_id', $this->id)
            ->groupBy('lesson_keywords.keyword')
            ->addSelect('lesson_keywords.keyword')
            ->pluck('satisfied_user_count', 'keyword');

        return collect(SatisfactionKeyword::getValues())
            ->map(fn (string $keyword) => ['keyword' => $keyword, 'count' => (int) ($userCounts[$keyword] ?? 0)])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    public function getTopKeywords(): array
    {
        return collect($this->getKeywordCounts())
            ->filter(fn (array $keywordCount) => $keywordCount['count'] > 0)
            ->take(self::TOP_KEYWORD_COUNT)
            ->values()
            ->all();
    }

    public function getNewSatisfactionCount(): int
    {
        $checkedAt = $this->trainerProfile->satisfaction_checked_at;

        return Lesson::query()
            ->where('trainer_id', $this->id)
            ->where('status', LessonStatus::COMPLETED)
            ->where('satisfaction', LessonSatisfaction::LIKE)
            ->when($checkedAt !== null, fn (Builder $query) => $query->where('satisfaction_responded_at', '>', $checkedAt))
            ->count();
    }

    public function loadTrainerDetail(?int $currentCenterId): static
    {
        $this->load([
            'trainerProfile.certificates' => fn ($certificateQuery) => $certificateQuery->orderByDesc('acquired_year')->orderBy('id'),
            'centerTrainers' => fn ($centerTrainerQuery) => $centerTrainerQuery
                ->with('center')
                ->where('status', '!=', CenterTrainerStatus::RESIGNED)
                ->whereCenterNotDeleted()
                ->orderByDesc('joined_on')
                ->orderByDesc('id'),
        ])->loadSatisfiedUserCount();

        $this->topKeywords = $this->getTopKeywords();

        $this->centerTrainers->each(fn (CenterTrainer $centerTrainer) => $centerTrainer->setAttribute(
            'is_current',
            (int) ($currentCenterId !== null && (int) $centerTrainer->center_id === $currentCenterId),
        ));

        return $this;
    }

    protected function eraseOwnRecords(): void
    {
        $trainerProfile = $this->trainerProfile;
        $trainerProfile->certificates()->delete();
        $this->eraseMedia($trainerProfile);
        $trainerProfile->update(['career_started_year' => null, 'specialties' => null, 'introduction' => null, 'one_line_introduction' => null]);

        $this->receivedReviews()->whereNotNull('reply')->update(['reply' => null, 'replied_at' => null]);

        Block::query()->where('trainer_id', $this->id)->delete();
        TrainerBlock::query()->where('trainer_id', $this->id)->delete();

        // 카카오, Apple 연결을 지운다. 정지했거나 신고를 확인 중인 계정은 연락처처럼 남겨 다시 가입하지 못하게 한다
        if (!$this->isSuspended() && !$this->hasPendingReport()) {
            DB::table('trainer_social_accounts')->where('trainer_id', $this->id)->delete();
        }

        // 회차 복구 요청에 트레이너가 적은 사유
        DB::table('lesson_requests')->where('trainer_id', $this->id)->where('type', 'RESTORE')->update(['reason' => null]);

        // 개인별 탈퇴 사유는 복구 기간이 지나면 남기지 않는다
        $this->update(['withdraw_reason' => null]);
    }

    public function trainingCenters()
    {
        return $this->belongsToMany(Center::class, 'center_trainers', 'trainer_id', 'center_id')
            ->withPivot('status', 'joined_on')
            ->withTimestamps();
    }

    public function centerTrainers()
    {
        return $this->hasMany(CenterTrainer::class);
    }

    public function trainerUsers()
    {
        return $this->hasMany(TrainerUser::class);
    }

    public function trainerProfile()
    {
        return $this->hasOne(TrainerProfile::class);
    }

    public function receivedReviews()
    {
        return $this->hasMany(Review::class);
    }

    public function availabilities()
    {
        return $this->hasMany(Availability::class);
    }

    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    public function writtenRoutines()
    {
        return $this->hasMany(Routine::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }
}
