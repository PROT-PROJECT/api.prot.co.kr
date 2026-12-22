<?php

namespace App\Models;

use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\HasMedia;

/*
 * 트레이너 프로필 (경력, 전문분야, 소개, 사진 칸). 트레이너마다 한 행이고 트레이너 계정을 만들 때 같이 생긴다.
 * 대표 사진, 이름, 성별은 Trainer 값이다
 */
class TrainerProfile extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    // 회원이 지금 센터에서 볼 수 없는 트레이너의 프로필, 리뷰를 열 때
    const NOT_CENTER_TRAINER_MESSAGE = '이 헬스장의 트레이너가 아닙니다.';

    // 소개, 한 줄 소개 최대 길이 (ProfileIntroFields INTRO_MAX_LENGTH, ONE_LINE_MAX_LENGTH)
    const INTRODUCTION_MAX_LENGTH = 200;
    const ONE_LINE_INTRODUCTION_MAX_LENGTH = 80;

    // 사진 칸 최대 개수. 화면에 최댓값이 없어 정했다
    const MAX_PHOTO_COUNT = 10;

    // 경력 시트에서 받는 년차 범위. 최댓값이 화면에 없어 50 으로 둔다
    const MIN_CAREER_YEARS = 1;
    const MAX_CAREER_YEARS = 50;

    // 검색필터 경력 구간(career_range)마다 [가장 적은 년차, 가장 많은 년차]. 끝이 없는 구간은 null 이고 경력 전체는 값을 보내지 않는다
    const CAREER_RANGES = [
        'one_to_three' => [1, 3],
        'four_to_seven' => [4, 7],
        'eight_or_more' => [8, null],
    ];

    protected $collection = 'photo_imgs';

    protected $guarded = ['id'];

    // 전문분야는 TrainerSpecialty 값 배열이다 (여러 개, 정해야할것 06-1)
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

    // 년차 (경력 시트 "총 경력 8 년차", 카드 "8년차"). 올해 - 시작한 해 + 1 이라 해가 바뀌면 1 는다 (정해야할것 06-2). 경력이 비면 null
    public function getCareerYears(): ?int
    {
        if ($this->career_started_year === null) {
            return null;
        }

        return now()->year - $this->career_started_year + 1;
    }

    // 받은 년차를 시작한 해로 바꾼다. 년차가 비면 null
    public static function toCareerStartedYear(?int $careerYears): ?int
    {
        if ($careerYears === null) {
            return null;
        }

        return now()->year - $careerYears + 1;
    }

    // 검색필터 경력 구간 (년차가 구간 안). 경력이 빈 프로필은 어느 구간에도 들지 않는다
    public function scopeWhereCareerRange(Builder $query, string $careerRange): void
    {
        [$minYears, $maxYears] = self::CAREER_RANGES[$careerRange];
        $column = $query->qualifyColumn('career_started_year');

        // 년차가 많을수록 시작한 해가 이르다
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
