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

/*
 * TestSeeder 가 만든 06 트레이너 프로필과 리뷰 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(요일, 달의 처음과 끝, 새벽, 자정 직후, 밤)가 같이 쓴다.
 * 년차는 시더를 돌린 해 기준이고, 리뷰는 지금 기준 상대 시각이다 (화면 문구 리뷰는 3일 전, 1주 전, 15일 전)
 */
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

    // 응답의 시각(UTC ISO 8601)을 서울 날짜로
    private static function toSeoulDate(string $dateTime): string
    {
        return Carbon::parse($dateTime)->timezone(config('app.timezone'))->toDateString();
    }

    // 트레이너 카드의 만족한 회원 수와 그 순서 (만족 회원 많은순). 김민수는 박민지 리뷰가 없는 날의 수다 (getSeededSatisfiedUserCounts)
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

    /*
     * 트레이너 전체 탐색 카드 (이지훈이 본다): 년차, 만족한 회원 수, 대표 사진, 도현 스트레칭/요가.
     * Figma 카드 "♥ 128" 은 예시 값이라 시더 값을 따른다
     */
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

        // 트레이너앱 회원 만족도 (김민수): 같은 만족한 회원 수와 "신규 2" (시더가 최근 좋아요 2개 앞에서 확인한 것으로 둔다)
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

        // 가입하고 아직 고치지 않은 프로필
        foreach (['박정호', '김재현'] as $name) {
            $this->assertEquals([null, null, null], [$cardOf($name)['trainer_profile']['career_years'], $cardOf($name)['trainer_profile']['specialties'], $cardOf($name)['trainer_profile']['introduction']], $name);
        }
        $this->assertNull($rows->firstWhere('name', '노수민'));

        // 이름 검색 "김". Figma 검색 결과 4명에 강남점 활동중인 김재현이 더 나온다
        $searched = collect($this->json('get', '/api/trainers', ['word' => '김'])->assertStatus(200)->json('data'))->pluck('name');
        $this->assertEqualsCanonicalizing(['김민수', '김다은', '김태성', '김지원', '김재현'], $searched->all());

        // 분야 칩 재활은 김민수
        $this->assertEquals(['김민수'], collect($this->json('get', '/api/trainers', ['specialties' => [TrainerSpecialty::REHAB]])->json('data'))->pluck('name')->all());
    }

    // 프로필확인_회원: 김민수 사진 5장, 소개, 자격증(취득연도 내림차순, 생활스포츠지도사 2급 인증), 소속 센터(강남점이 지금 센터)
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

    /*
     * 회원 프로필 최근 리뷰와 리뷰 전체보기: 첫 카드는 이도윤 8회차 ("이○○ PT 8회차", 3일 전, 친절해요, 꼼꼼해요, 하체전문). 나만 보기는 세지 않는다.
     * 트레이너 내 프로필 최근 리뷰는 나만 보기를 넣어 센다 ("리뷰 128개"). 3일 전 리뷰가 셋이라 이지훈 "11회차 진행 중" 은 둘째다 (Figma 는 이지훈, 박민지).
     * 박민지 리뷰는 박민지가 김민수와 끝낸 수업(이번달 정산 수업)이 있을 때만 있고, 3일 전 리뷰 셋보다 앞이다
     */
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

    // 리뷰는 그 트레이너의 끝난 수업 하나에 하나이고, 수업이 끝난 뒤 시더를 돌린 시각보다 앞에 썼다. 답글도 시더를 돌린 시각보다 앞이다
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

        // 리뷰를 받은 수업은 쓴 회원이 그 센터에 가입한 날 뒤다
        $beforeJoined = $reviews->load('centerUser')->filter(fn (Review $review) => substr($review->lesson->scheduled_started_at, 0, 10) < $review->centerUser->joined_on);
        $this->assertCount(0, $beforeJoined, $beforeJoined->pluck('id')->toJson());
    }

    /*
     * 리뷰를 채운 이용권(모든 수업에 리뷰가 있는 이용권)이 다른 화면 시더 값을 바꾸지 않는다.
     * 주 예시 회원 이지훈에게 없고, 03 대시보드 지난달 대비 PT 등록 수에 들지 않게 지난달 1일보다 앞에 샀다
     */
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

        // 이지훈의 이용권은 김민수 다회권, 1회 PT권과 이지원 무료 체험, 16 마이 총 PT 를 채우는 지난 이용권(퇴사한 조현우, 리뷰가 없다)뿐이다
        $leeJihoon = CenterUser::query()->where('name', '이지훈')->firstOrFail();
        $this->assertEqualsCanonicalizing(['김민수', '이지원', TestSeeder::LEE_JIHOON_PAST_TRAINER], $leeJihoon->ptTickets()->with('trainer')->get()->pluck('trainer.name')->unique()->values()->all());
        $this->assertEquals(1, $leeJihoon->ptTickets()->where('trainer_id', $this->getSeededTrainerOf('이지원')->id)->count());
        $this->assertEquals(1, $leeJihoon->ptTickets()->where('trainer_id', $this->getSeededTrainerOf(TestSeeder::LEE_JIHOON_PAST_TRAINER)->id)->count());
    }

    // 트레이너와 회원 연결 시각은 그 연결의 첫 수업(CANCELED 제외)보다 늦지 않다 (이용권을 사거나 코드를 넣어 이어진 뒤에 수업한다)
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
