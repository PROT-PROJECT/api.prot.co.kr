<?php

namespace App\Models;

use App\Enums\LessonStatus;
use App\Enums\UserStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Query\Builder as QueryBuilder;

class TrainerUser extends BaseModel
{
    use HasFactory;

    const NEW_DAYS = 7;

    const COACHING_MEMO_MAX_LENGTH = 1000;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function getUserStatus(): string
    {
        if (!$this->centerUser->hasAlive()) {
            return UserStatus::EXPIRED;
        }

        if (!$this->centerUser->hasEndsAfterExpiring()) {
            return UserStatus::EXPIRING;
        }

        if ($this->isNew()) {
            return UserStatus::NEW;
        }

        return UserStatus::ACTIVE;
    }

    public function scopeWhereUserStatus(Builder $query, string $status): void
    {
        match ($status) {
            UserStatus::EXPIRED => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive(false)),
            UserStatus::EXPIRING => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring(false)),
            UserStatus::NEW => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring())
                ->whereNew(),
            UserStatus::ACTIVE => $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->whereAlive()->whereEndsAfterExpiring())
                ->whereNot(fn (Builder $notQuery) => $notQuery->whereNew()),
        };
    }

    public function scopeWithUserStatusValues(Builder $query): void
    {
        $query->with(['centerUser' => fn ($centerUserQuery) => $centerUserQuery->withAliveValues()])
            ->withHasCompletedLesson();
    }

    public function scopeWithHasCompletedLesson(Builder $query): void
    {
        $query->addSelect(['has_completed_lesson' => $this->completedLessonQuery($query)->selectRaw('1')->limit(1)]);
    }

    public function scopeWithActivityValues(Builder $query): void
    {
        $query->addSelect([
            'last_activity_at' => $this->pairLessonQuery($query)
                ->where('lessons.status', '!=', LessonStatus::CANCELED)
                ->where('lessons.scheduled_started_at', '<=', today()->endOfDay()->format('Y-m-d H:i:s'))
                ->selectRaw('max(lessons.scheduled_started_at)'),
            'completed_lesson_count' => $this->completedLessonQuery($query)->selectRaw('count(*)'),
        ]);
    }

    public function scopeWhereManagedBy(Builder $query, int $trainerId, int $centerId): void
    {
        $query->where($query->qualifyColumn('trainer_id'), $trainerId)
            ->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery
                ->where($centerUserQuery->qualifyColumn('center_id'), $centerId)
                ->whereNull($centerUserQuery->qualifyColumn('deleted_at')));
    }

    public function scopeWhereNew(Builder $query): void
    {
        $query->where($query->qualifyColumn('created_at'), '>=', self::getNewDate())
            ->whereNotExists($this->completedLessonQuery($query)->selectRaw('1'));
    }

    public function isNew(): bool
    {
        if (Carbon::parse($this->created_at)->lt(self::getNewDate())) {
            return false;
        }

        return !$this->hasCompletedLesson();
    }

    public function hasCompletedLesson(): bool
    {
        if (array_key_exists('has_completed_lesson', $this->attributes)) {
            return $this->has_completed_lesson !== null;
        }

        return $this->lessonQuery()->where('status', LessonStatus::COMPLETED)->exists();
    }

    public function getLessonNumber(): int
    {
        $completedLessonCount = array_key_exists('completed_lesson_count', $this->attributes)
            ? (int) $this->completed_lesson_count
            : $this->lessonQuery()->where('status', LessonStatus::COMPLETED)->count();

        return $completedLessonCount + 1;
    }

    public function getTodayLesson(): ?Lesson
    {
        return $this->lessonQuery()->with('journal')->where('status', LessonStatus::IN_PROGRESS)->scheduledOn(today()->toDateString())->first()
            ?? $this->lessonQuery()->with('journal')->upcoming()->scheduledOn(today()->toDateString())->first();
    }

    public static function getNewDate(): Carbon
    {
        return today()->subDays(self::NEW_DAYS);
    }

    public function lessonQuery(): Builder
    {
        return Lesson::query()
            ->where('trainer_id', $this->trainer_id)
            ->where('center_user_id', $this->center_user_id);
    }

    private function pairLessonQuery(Builder $query): QueryBuilder
    {
        return Lesson::query()
            ->whereColumn('lessons.trainer_id', $query->qualifyColumn('trainer_id'))
            ->whereColumn('lessons.center_user_id', $query->qualifyColumn('center_user_id'))
            ->toBase();
    }

    private function completedLessonQuery(Builder $query): QueryBuilder
    {
        return $this->pairLessonQuery($query)->where('lessons.status', LessonStatus::COMPLETED);
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
