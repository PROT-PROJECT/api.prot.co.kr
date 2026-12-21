<?php

namespace Tests\Concerns;

use App\Enums\LessonStatus;
use App\Enums\LessonSatisfaction;
use App\Enums\SatisfactionKeyword;
use App\Enums\TrainerSpecialty;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

trait AssertsSeededTrainerScreens
{
    private function getSeededUser(string $name): User
    {
        return User::query()->findOrFail(CenterUser::query()->where('name', $name)->firstOrFail()->user_id);
    }

    private function getSeededTrainerOf(string $name): Trainer
    {
        return Trainer::query()->where('name', $name)->firstOrFail();
    }

    private static function toSeoulDate(string $dateTime): string
    {
        return Carbon::parse($dateTime)->timezone(config('app.timezone'))->toDateString();
    }

    private const SEEDED_SATISFIED_USER_COUNTS = ['김민수' => 6, '최서연' => 5, '도현' => 5, '이지원' => 4, '박민수' => 4, '박정호' => 0];

    private const SEEDED_SATISFACTION_ORDER = ['김민수', '최서연', '도현', '이지원', '박민수'];

    private function hasSeededParkMinjiReview(): bool
    {
        return Review::query()
            ->where('trainer_id', $this->getSeededTrainerOf('김민수')->id)
            ->where('center_user_id', CenterUser::query()->where('name', '박민지')->firstOrFail()->id)
            ->exists();
    }

    private function getSeededSatisfiedUserCounts(): array
    {
        return [...self::SEEDED_SATISFIED_USER_COUNTS, '김민수' => self::SEEDED_SATISFIED_USER_COUNTS['김민수'] + (int) $this->hasSeededParkMinjiReview()];
    }

    private function getSeededKimMinsuKeywordCounts(): array
    {
        $parkMinjiKeywords = $this->hasSeededParkMinjiReview() ? TestSeeder::PARK_MINJI_REVIEW_KEYWORDS : [];

        return collect(TestSeeder::KIM_MINSU_KEYWORD_COUNTS)
            ->map(fn (int $count, string $keyword) => ['keyword' => $keyword, 'count' => $count + (int) in_array($keyword, $parkMinjiKeywords, true)])
            ->values()
            ->all();
    }

    private static function getSeededTopKeywords(string $trainerName): array
    {
        $userKeywords = collect(TestSeeder::REVIEW_LESSON_KEYWORDS[$trainerName]);

        return collect(SatisfactionKeyword::getValues())
            ->map(fn (string $keyword) => ['keyword' => $keyword, 'count' => $userKeywords->filter(fn (array $keywords) => in_array($keyword, $keywords, true))->count()])
            ->sortByDesc('count')
            ->take(3)
            ->values()
            ->all();
    }

    protected function assertSeededTrainerCards(): void
    {
        $rows = collect($this->actingAs($this->getSeededUser('이지훈'))->json('get', '/api/trainers', ['per_page' => 50])->assertStatus(200)->json('data'));
        $cardOf = fn (string $name) => $rows->firstWhere('name', $name);

        foreach (TestSeeder::TRAINER_CAREER_YEARS as $name => $careerYears) {
            $this->assertEquals($careerYears, $cardOf($name)['trainer_profile']['career_years'], $name);
        }

        $satisfiedUserCounts = $this->getSeededSatisfiedUserCounts();
        foreach ($satisfiedUserCounts as $name => $satisfiedUserCount) {
            $this->assertEquals($satisfiedUserCount, $cardOf($name)['satisfied_user_count'], $name);
        }

        $this->actingAs($this->getSeededTrainerOf('김민수'))->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', $satisfiedUserCounts['김민수'])
            ->assertJsonPath('data.new_count', TestSeeder::SATISFACTION_NEW_COUNT)
            ->assertJsonPath('data.keyword_counts', $this->getSeededKimMinsuKeywordCounts());
        $this->actingAs($this->getSeededUser('이지훈'));

        $this->assertArrayNotHasKey('top_keywords', $cardOf('김민수'));
        foreach (['이지원', '박민수', '최서연', '도현'] as $name) {
            $this->json('get', "/api/trainers/{$cardOf($name)['id']}")->assertStatus(200)->assertJsonPath('data.top_keywords', self::getSeededTopKeywords($name));
        }

        $this->assertEquals(self::SEEDED_SATISFACTION_ORDER, $rows->take(count(self::SEEDED_SATISFACTION_ORDER))->pluck('name')->all());

        $this->assertEquals([[TrainerSpecialty::STRETCHING_YOGA], null], [$cardOf('도현')['trainer_profile']['specialties'], $cardOf('도현')['img']]);
        foreach (['김민수' => 1, '이지원' => 2, '박민수' => 3, '최서연' => 4] as $name => $photoNumber) {
            $this->assertEquals("trainer_photo_{$photoNumber}.png", $cardOf($name)['img']['name'], $name);
        }

        foreach (['박정호', '김재현'] as $name) {
            $this->assertEquals([null, null, null], [$cardOf($name)['trainer_profile']['career_years'], $cardOf($name)['trainer_profile']['specialties'], $cardOf($name)['trainer_profile']['introduction']], $name);
        }
        $this->assertNull($rows->firstWhere('name', '노수민'));

        $searched = collect($this->json('get', '/api/trainers', ['word' => '김'])->assertStatus(200)->json('data'))->pluck('name');
        $this->assertEqualsCanonicalizing(['김민수', '김다은', '김태성', '김지원', '김재현'], $searched->all());

        $this->assertEquals(['김민수'], collect($this->json('get', '/api/trainers', ['specialties' => [TrainerSpecialty::REHAB]])->json('data'))->pluck('name')->all());
    }

    protected function assertSeededKimMinsuProfile(): void
    {
        $kimMinsu = $this->getSeededTrainerOf('김민수');
        $data = $this->actingAs($this->getSeededUser('이지훈'))->json('get', "/api/trainers/{$kimMinsu->id}")->assertStatus(200)->json('data');

        $this->assertCount(5, $data['trainer_profile']['photo_imgs']);
        $this->assertEquals('튼튼한 하체를 만들어드릴게요', $data['trainer_profile']['one_line_introduction']);
        $this->assertStringStartsWith('8년차 트레이너 김민수입니다.', $data['trainer_profile']['introduction']);
        $this->assertLessThanOrEqual(200, mb_strlen($data['trainer_profile']['introduction']));

        $certificates = collect($data['trainer_profile']['certificates']);
        $this->assertEquals([['NSCA-CSCS', 'NSCA', 2019], ['생활스포츠지도사 2급', '문화체육관광부', 2018]], $certificates->map(fn (array $certificate) => [$certificate['name'], $certificate['issuer'], $certificate['acquired_year']])->all());
        $this->assertEquals([false, true], $certificates->map(fn (array $certificate) => $certificate['verified_at'] !== null)->all());

        $centers = collect($data['centers'])->mapWithKeys(fn (array $centerTrainer) => [$centerTrainer['center']['name'] => $centerTrainer['is_current']])->sortKeys()->all();
        $this->assertEquals(['스트롱핏 강남점' => 1, '짐무드 선릉점' => 0], $centers);

        $topKeywords = array_slice($this->getSeededKimMinsuKeywordCounts(), 0, 3);
        $this->assertEquals($topKeywords, $data['top_keywords']);
        $this->actingAs($kimMinsu)->json('get', '/api/trainer/profile')->assertStatus(200)->assertJsonPath('data.top_keywords', $topKeywords);
    }

    protected function assertSeededKimMinsuRecentReviews(): void
    {
        $kimMinsu = $this->getSeededTrainerOf('김민수');

        $userReviews = $this->actingAs($this->getSeededUser('이지훈'))->json('get', "/api/trainers/{$kimMinsu->id}/reviews", ['per_page' => 2])->assertStatus(200);
        $userReviews->assertJsonPath('meta.total', TestSeeder::TRAINER_REVIEW_COUNTS['김민수'] - TestSeeder::KIM_MINSU_REVIEW_SUMMARY['private_count']);
        $first = $userReviews->json('data.0');
        $this->assertEquals(['이○○', 8, TestSeeder::LEE_DOYOON_REVIEW, now()->subDays(3)->toDateString()], [
            $first['author_name'], $first['round'], $first['content'], self::toSeoulDate($first['created_at']),
        ]);

        $trainerReviews = $this->actingAs($kimMinsu)->json('get', '/api/trainer/reviews', ['per_page' => 5])->assertStatus(200)->assertJsonPath('meta.total', TestSeeder::TRAINER_REVIEW_COUNTS['김민수']);
        $this->assertEquals(
            [['이도윤', TestSeeder::LEE_DOYOON_REVIEW], ['이지훈', TestSeeder::LEE_JIHOON_RECENT_REVIEW], ['이지훈', TestSeeder::LEE_JIHOON_REPLIED_REVIEW]],
            collect($trainerReviews->json('data'))->take(3)->map(fn (array $review) => [$review['author_name'], $review['content']])->all()
        );
        $replied = $trainerReviews->json('data.2');
        $this->assertEquals(TestSeeder::LEE_JIHOON_REVIEW_REPLY, $replied['reply']);

        $this->actingAs($this->getSeededUser('이지훈'));
        foreach ([TestSeeder::LEE_JIHOON_RECENT_REVIEW => TestSeeder::LEE_JIHOON_RECENT_REVIEW_KEYWORDS, TestSeeder::LEE_JIHOON_REPLIED_REVIEW => TestSeeder::LEE_JIHOON_REPLIED_REVIEW_KEYWORDS] as $content => $keywords) {
            $lessonId = Review::query()->where('content', $content)->sole()->lesson_id;
            $satisfaction = $this->json('get', "/api/lessons/{$lessonId}/satisfaction")->assertStatus(200)->json('data');
            $this->assertEquals([LessonSatisfaction::LIKE, $keywords, $content], [$satisfaction['lesson']['satisfaction'], $satisfaction['keywords'], $satisfaction['review']['content']], $content);
        }
        $leeDoyoonLesson = Review::query()->where('content', TestSeeder::LEE_DOYOON_REVIEW)->sole()->lesson;
        $this->assertEquals([LessonSatisfaction::LIKE, TestSeeder::LEE_DOYOON_REVIEW_KEYWORDS], [$leeDoyoonLesson->satisfaction, $leeDoyoonLesson->getKeywordValues()]);

        $parkMinjiId = CenterUser::query()->where('name', '박민지')->firstOrFail()->id;
        $parkMinjiReview = Review::query()->where('trainer_id', $kimMinsu->id)->where('center_user_id', $parkMinjiId)->first();
        $hasCompletedLesson = Lesson::query()->where('trainer_id', $kimMinsu->id)->where('center_user_id', $parkMinjiId)->where('status', LessonStatus::COMPLETED)
            ->where('ended_at', '<=', now()->subDays(3)->subHours(3)->format('Y-m-d H:i:s'))
            ->exists();
        $this->assertEquals($hasCompletedLesson, $parkMinjiReview !== null);
        if ($parkMinjiReview) {
            $this->assertEquals(TestSeeder::PARK_MINJI_REVIEW, $parkMinjiReview->content);
            $this->assertLessThanOrEqual(now()->subDays(3)->subHours(2)->format('Y-m-d H:i:s'), $parkMinjiReview->created_at->format('Y-m-d H:i:s'));
            $this->assertEquals([LessonSatisfaction::LIKE, TestSeeder::PARK_MINJI_REVIEW_KEYWORDS], [$parkMinjiReview->lesson->satisfaction, $parkMinjiReview->lesson->getKeywordValues()]);
        }
    }

    protected function assertSeededKimMinsuReviewSummary(): void
    {
        $kimMinsu = $this->getSeededTrainerOf('김민수');
        $summary = $this->actingAs($kimMinsu)->json('get', '/api/trainer/reviews/summary')->assertStatus(200)->json('data');

        $this->assertEquals(TestSeeder::KIM_MINSU_REVIEW_SUMMARY, collect($summary)->only(array_keys(TestSeeder::KIM_MINSU_REVIEW_SUMMARY))->all());

        $private = collect($this->json('get', '/api/trainer/reviews', ['tab' => 'private'])->assertStatus(200)->json('data'));
        $this->assertCount(2, $private);
        $parkJiyoung = $private->firstWhere('author_name', '박지영');
        $this->assertEquals([TestSeeder::PARK_JIYOUNG_PRIVATE_REVIEW, null], [$parkJiyoung['content'], $parkJiyoung['reply']]);
        $this->assertLessThan(now()->subDays(3)->subHours(2)->toIso8601String(), Carbon::parse($parkJiyoung['created_at'])->timezone(config('app.timezone'))->toIso8601String());

        $this->assertNull(Review::query()->findOrFail($parkJiyoung['id'])->lesson->satisfaction);
        $this->assertTrue(Review::query()->where('trainer_id', $kimMinsu->id)->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->whereNull('satisfaction')->doesntHave('keywords'))->exists());
        $this->assertFalse(Lesson::query()->where('satisfaction', LessonSatisfaction::DISLIKE)->exists());
        $this->assertFalse(Lesson::query()->where(fn ($lessonQuery) => $lessonQuery->whereNull('satisfaction')->orWhere('satisfaction', '!=', LessonSatisfaction::LIKE))->has('keywords')->exists());
        $this->assertFalse(Review::query()->where('trainer_id', $this->getSeededTrainerOf('박정호')->id)->exists());
    }

    protected function assertSeededReviewTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $reviews = Review::query()->with('lesson')->get();

        $this->assertEquals(array_sum(TestSeeder::TRAINER_REVIEW_COUNTS), $reviews->count());
        $this->assertEquals(0, $reviews->filter(fn (Review $review) => $review->created_at->format('Y-m-d H:i:s') >= $now || ($review->replied_at !== null && $review->replied_at >= $now))->count());

        $invalid = $reviews->reject(fn (Review $review) => $review->lesson->status === LessonStatus::COMPLETED
            && $review->lesson->trainer_id === $review->trainer_id
            && $review->lesson->center_user_id === $review->center_user_id
            && $review->lesson->ended_at <= $review->created_at->format('Y-m-d H:i:s'));
        $this->assertCount(0, $invalid, $invalid->pluck('id')->toJson());

        $beforeJoined = $reviews->load('centerUser')->filter(fn (Review $review) => substr($review->lesson->scheduled_started_at, 0, 10) < $review->centerUser->joined_on);
        $this->assertCount(0, $beforeJoined, $beforeJoined->pluck('id')->toJson());
    }

    protected function assertReviewFillerTicketsKeepOtherScreens(): void
    {
        $fillerTickets = PtTicket::query()
            ->whereHas('lessons')
            ->whereDoesntHave('lessons', fn ($lessonQuery) => $lessonQuery->whereDoesntHave('review'))
            ->get();

        $this->assertNotEmpty($fillerTickets);
        $this->assertFalse($fillerTickets->contains('center_user_id', CenterUser::query()->where('name', '이지훈')->firstOrFail()->id));

        $previousMonthStart = today()->startOfMonth()->subMonthNoOverflow()->format('Y-m-d H:i:s');
        $this->assertCount(0, $fillerTickets->filter(fn (PtTicket $ptTicket) => $ptTicket->created_at->format('Y-m-d H:i:s') >= $previousMonthStart));

        $leeJihoon = CenterUser::query()->where('name', '이지훈')->firstOrFail();
        $this->assertEqualsCanonicalizing(['김민수', '이지원', TestSeeder::LEE_JIHOON_PAST_TRAINER], $leeJihoon->ptTickets()->with('trainer')->get()->pluck('trainer.name')->unique()->values()->all());
        $this->assertEquals(1, $leeJihoon->ptTickets()->where('trainer_id', $this->getSeededTrainerOf('이지원')->id)->count());
        $this->assertEquals(1, $leeJihoon->ptTickets()->where('trainer_id', $this->getSeededTrainerOf(TestSeeder::LEE_JIHOON_PAST_TRAINER)->id)->count());
    }

    protected function assertTrainerUsersLinkedBeforeFirstLesson(): void
    {
        $firstStartedAts = Lesson::query()
            ->where('status', '!=', LessonStatus::CANCELED)
            ->groupBy('trainer_id', 'center_user_id')
            ->selectRaw('trainer_id, center_user_id, min(scheduled_started_at) as first_started_at')
            ->get()
            ->mapWithKeys(fn (Lesson $lesson) => ["{$lesson->trainer_id}|{$lesson->center_user_id}" => $lesson->first_started_at]);

        $lateLinks = TrainerUser::query()
            ->with(['trainer', 'centerUser'])
            ->get()
            ->filter(function (TrainerUser $trainerUser) use ($firstStartedAts) {
                $firstStartedAt = $firstStartedAts["{$trainerUser->trainer_id}|{$trainerUser->center_user_id}"] ?? null;

                return $firstStartedAt !== null && $trainerUser->created_at->format('Y-m-d H:i:s') > $firstStartedAt;
            })
            ->map(fn (TrainerUser $trainerUser) => "{$trainerUser->trainer->name}-{$trainerUser->centerUser->name} {$trainerUser->created_at}")
            ->values();

        $this->assertCount(0, $lateLinks, $lateLinks->toJson(JSON_UNESCAPED_UNICODE));
    }
}
