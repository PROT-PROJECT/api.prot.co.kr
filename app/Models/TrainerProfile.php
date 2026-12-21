<?php

namespace App\Models;

use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\HasMedia;

class TrainerProfile extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    const NOT_CENTER_TRAINER_MESSAGE = '이 헬스장의 트레이너가 아닙니다.';

    const INTRODUCTION_MAX_LENGTH = 200;
    const ONE_LINE_INTRODUCTION_MAX_LENGTH = 80;

    const MAX_PHOTO_COUNT = 10;

    const MIN_CAREER_YEARS = 1;
    const MAX_CAREER_YEARS = 50;

    const CAREER_RANGES = [
        'one_to_three' => [1, 3],
        'four_to_seven' => [4, 7],
        'eight_or_more' => [8, null],
    ];

    protected $collection = 'photo_imgs';

    protected $guarded = ['id'];

    protected $casts = [
        'specialties' => 'array',
    ];

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('photo_imgs');
    }

    public function photoImgs()
    {
        $this->collection = 'photo_imgs';
        return $this;
    }

    public function getCareerYears(): ?int
    {
        if ($this->career_started_year === null) {
            return null;
        }

        return now()->year - $this->career_started_year + 1;
    }

    public static function toCareerStartedYear(?int $careerYears): ?int
    {
        if ($careerYears === null) {
            return null;
        }

        return now()->year - $careerYears + 1;
    }

    public function scopeWhereCareerRange(Builder $query, string $careerRange): void
    {
        [$minYears, $maxYears] = self::CAREER_RANGES[$careerRange];
        $column = $query->qualifyColumn('career_started_year');

        $query->where($column, '<=', self::toCareerStartedYear($minYears));

        if ($maxYears !== null) {
            $query->where($column, '>=', self::toCareerStartedYear($maxYears));
        }
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function certificates()
    {
        return $this->hasMany(TrainerCertificate::class);
    }
}
