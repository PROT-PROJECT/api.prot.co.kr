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

/*
 * 트레이너 계정. 회원(User)과 테이블(trainers), 가드(trainer), 로그인 API(/api/trainer/sign-in)를 따로 쓴다.
 * 트레이너 API(/api/trainer/...)는 trainer 미들웨어(TrainerMiddleware)가 이 가드의 토큰으로만 통과시킨다.
 * 다른 표의 trainer_id 는 이 표를 가리킨다
 */
class Trainer extends Authenticatable implements HasMedia, JWTSubject
{
    use HasFactory, UseMedia, SoftDeletes, CreatesWithUniqueCode, JoinsByContact, ReceivesNotifications, HasCurrentCenter, ErasesPersonalInfo, SuspendsAccount, RecordsConsents;

    // 대표가 PT 상품, PT 이용권의 담당으로 정지된 트레이너를 골랐을 때. 대표 응답에는 정지 여부가 없어 이 문구로 알린다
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

    // 대표 사진 (트레이너 프로필 편집)
    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('img')->singleFile();
    }

    public function img()
    {
        $this->collection = 'img';
        return $this;
    }

    // 겹치지 않는 트레이너 코드. 지운 계정의 코드도 다시 주지 않는다
    public static function generateTrainerCode(): string
    {
        return StringUtils::uniqueCode(fn (string $code) => static::withTrashed()->where('trainer_code', $code)->exists());
    }

    // 트레이너 계정을 만든다. 트레이너 코드는 여기서 정한다 (동시 가입이 같은 코드를 골라도 새 코드로 다시 만든다)
    public static function createWithTrainerCode(array $attributes): static
    {
        return static::createWithUniqueCode('trainer_code', fn () => static::generateTrainerCode(), $attributes);
    }

    /*
     * 지금 센터(화면이 보낸 센터나 소속 센터 시트에서 고른 센터)로 쓸 수 있는지. 지금 센터 읽기는 HasCurrentCenter 에 있다.
     * 그 센터 소속이 없거나 퇴사(RESIGNED) 처리됐으면 지금 센터가 없는 것으로 본다 (00 공통 규칙 트레이너 지금 센터, 10).
     * 이용요금 결제가 끝난 센터도 쓸 수 없다 (고객 답 12-14, Center::isUsable)
     */
    public function canUseCenter(Center $center): bool
    {
        return $center->isUsable() && CenterTrainer::query()->whereWorking($center->id, $this->id)->exists();
    }

    // 그 센터에 활동중(ACTIVE)으로 소속된 트레이너 (06 회원 트레이너 전체 탐색, 프로필). 휴직, 퇴사, 다른 센터 트레이너는 빠진다 (정해야할것 06-3)
    public function scopeWhereActiveIn(Builder $query, int $centerId): void
    {
        $query->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
            ->where('center_id', $centerId)
            ->where('status', CenterTrainerStatus::ACTIVE));
    }

    // 그 명부 행과 TrainerUser 로 이어지고 그 센터 소속이 퇴사(RESIGNED)가 아닌 트레이너 (06 등록한 트레이너, 프로필). 휴직 중인 담당 트레이너도 남는다 (정해야할것 06-3)
    public function scopeWhereLinkedTo(Builder $query, CenterUser $centerUser): void
    {
        $query->whereHas('trainerUsers', fn (Builder $trainerUserQuery) => $trainerUserQuery->where('center_user_id', $centerUser->id))
            ->whereHas('centerTrainers', fn (Builder $centerTrainerQuery) => $centerTrainerQuery
                ->where('center_id', $centerUser->center_id)
                ->where('status', '!=', CenterTrainerStatus::RESIGNED));
    }

    // 수업에 만족한 회원 수(satisfied_user_count)를 같이 읽는다 (06 트레이너 카드 "♥ 128", 만족 회원 많은순)
    public function scopeWithSatisfiedUserCount(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        $query->selectSub(Lesson::satisfiedUserCountQuery()->whereColumn('lessons.trainer_id', $query->qualifyColumn('id')), 'satisfied_user_count');
    }

    // 읽어 둔 트레이너에 scopeWithSatisfiedUserCount 와 같은 값을 싣는다 (06 트레이너 프로필, 트레이너앱 내 프로필과 마이)
    public function loadSatisfiedUserCount(): static
    {
        $this->setAttribute('satisfied_user_count', $this->getSatisfiedUserCount());

        return $this;
    }

    /*
     * 수업에 만족한 회원 수. 이 트레이너의 수업에 좋아요로 응답한 회원 계정 수이고, 같은 회원이 여러 번 응답해도 한 명이다
     * (Figma 회원 만족도 · 트레이너 1:8729 "같은 회원이 여러 번 응답해도 한 명으로 계산해요."). 센터와 상관없이 센다
     */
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

    /*
     * 트레이너 상세 값을 싣는다 (06 회원 트레이너 프로필, 트레이너 내 프로필): 자격증(취득연도 내림차순), 퇴사하지 않은 소속 센터, 만족한 회원 수.
     * 소속 센터의 is_current 는 보는 사람의 지금 센터($currentCenterId)와 같으면 1 이다. 근무 센터 목록(02)처럼 지워진 센터는 뺀다
     */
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

    /*
     * 탈퇴 7일 뒤 지우는 트레이너의 값: 프로필(경력, 전문분야, 소개, 사진), 자격증, 리뷰 답글, 차단.
     * 소속, 담당 회원, 상품, 수업일지, 루틴은 센터의 기록이라 남긴다. 트레이너 코드는 지운 계정의 코드를 다시 주지 않으려고 남긴다 (generateTrainerCode)
     */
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

    // 소속 센터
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

    // 이어진 회원 (06 등록한 트레이너, 11 트레이너 회원 목록)
    public function trainerUsers()
    {
        return $this->hasMany(TrainerUser::class);
    }

    // 트레이너 프로필 (06). 트레이너마다 한 행이고 트레이너 가입 때 생긴다
    public function trainerProfile()
    {
        return $this->hasOne(TrainerProfile::class);
    }

    // 받은 리뷰 (06). 나만 보기도 들어 있다
    public function receivedReviews()
    {
        return $this->hasMany(Review::class);
    }

    // 가능시간 (07)
    public function availabilities()
    {
        return $this->hasMany(Availability::class);
    }

    // 받은 PT 예약 신청 (07)
    public function ptBookings()
    {
        return $this->hasMany(PtBooking::class);
    }

    // 쓴 루틴 (09)
    public function writtenRoutines()
    {
        return $this->hasMany(Routine::class);
    }

    // 참여한 대화 (12 회원과 트레이너, 대표와 트레이너 대화)
    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }
}
