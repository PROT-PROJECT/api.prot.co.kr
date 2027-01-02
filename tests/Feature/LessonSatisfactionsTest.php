<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\AvailabilityRepeat;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\SatisfactionKeyword;
use App\Http\Requests\LessonSatisfactionRequest;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\LessonKeyword;
use App\Models\Notification;
use App\Models\PushToken;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\Trainer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

/*
 * 06 수업 만족도: 회원앱 수업 만족도 화면(Figma 1:8275)의 조회와 응답, 트레이너앱 회원 만족도(1:8729)의 만족한 회원 수와 "신규 N", 확인.
 * 트레이너 카드와 프로필의 만족한 회원 수, 만족 회원 많은순은 TrainersTest 가 본다
 */
class LessonSatisfactionsTest extends BaseTestCase
{
    use CreatesLessons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
    }

    // 그 회원(기본 이지훈)의 그 트레이너(기본 김민수) 끝난 수업 (오늘 08:00 시작, 08:58 종료, 11회차)
    private function createCompletedLesson(array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        return $this->createLesson([
            'scheduled_started_at' => '2026-05-12 08:00:00',
            'started_at' => '2026-05-12 08:00:00',
            'ended_at' => '2026-05-12 08:58:00',
            'status' => LessonStatus::COMPLETED,
            ...$attributes,
        ], $centerUser, $trainer);
    }

    private function getSatisfaction(Lesson $lesson)
    {
        return $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}/satisfaction");
    }

    private function respond(Lesson $lesson, ?string $satisfaction, $account = null)
    {
        return $this->saveSatisfaction($lesson, ['satisfaction' => $satisfaction], $account);
    }

    private function saveSatisfaction(Lesson $lesson, array $data, $account = null)
    {
        return $this->actingAs($account ?? $this->user)->json('patch', "/api/lessons/{$lesson->id}/satisfaction", $data);
    }

    private function createLikedLesson(array $keywords, ?CenterUser $centerUser = null, ?Trainer $trainer = null, array $attributes = []): Lesson
    {
        $lesson = $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 09:00:00', ...$attributes], $centerUser, $trainer);

        foreach ($keywords as $keyword) {
            LessonKeyword::query()->create(['lesson_id' => $lesson->id, 'keyword' => $keyword]);
        }

        return $lesson;
    }

    private static function toKeywordCounts(array $counts): array
    {
        return collect($counts)->map(fn (int $count, string $keyword) => ['keyword' => $keyword, 'count' => $count])->values()->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝난_수업의_만족도_화면을_조회할_수_있다()
    {
        // 화면 위 카드 "PT 11회차 · 수업 완료", "김민수 트레이너"와 지금 응답(아직 없음). 김민수는 지금 센터 트레이너라 응답 완료 모달에 [트레이너 프로필 보기]가 있다
        $lesson = $this->createCompletedLesson();

        $data = $this->getSatisfaction($lesson)->assertStatus(200)->json('data');

        $this->assertEquals([$lesson->id, 11, LessonStatus::COMPLETED, '김민수', null], [$data['lesson']['id'], $data['lesson']['round'], $data['lesson']['status'], $data['lesson']['trainer']['name'], $data['lesson']['satisfaction']]);
        $this->assertEquals(1, $data['is_trainer_viewable']);
        $this->assertEquals([[], null], [$data['keywords'], $data['review']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업_만족도에_응답하고_다시_바꿀_수_있다()
    {
        $this->fakeFcm();
        $pushToken = PushToken::factory()->for($this->kimMinsu, 'account')->create();
        $lesson = $this->createCompletedLesson();

        // 좋아요: 응답과 응답 시각이 남고 수업 트레이너에게 수업 만족도 알림과 푸시가 간다. 누르면 트레이너 회원 만족도 화면이다 (트레이너앱 push 1:10839)
        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200)->assertJsonPath('data.lesson.satisfaction', LessonSatisfaction::LIKE);
        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-12 18:50:00'], [$lesson->fresh()->satisfaction, $lesson->fresh()->satisfaction_responded_at]);

        $notification = Notification::query()->sole();
        $this->assertTrue($notification->account->is($this->kimMinsu));
        $this->assertEquals(
            [NotificationType::SATISFACTION_RECEIVED, '수업 만족도', '회원의 수업 만족도 응답이 도착했어요.', $lesson->getMorphClass(), $lesson->id],
            [$notification->type, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );
        $this->assertEquals('/trainer/mypage/satisfaction', $this->getSentMessages()[$pushToken->token]['data']['url']);

        // 같은 응답을 다시 보내면 바뀌는 것이 없고 알림도 다시 가지 않는다
        $this->travel(10)->minutes();
        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200);
        $this->assertEquals('2026-05-12 18:50:00', $lesson->fresh()->satisfaction_responded_at);

        // 아쉬워요로 바꾸면 응답 시각이 바뀌고 트레이너에게 알리지 않는다
        $this->respond($lesson, LessonSatisfaction::DISLIKE)->assertStatus(200)->assertJsonPath('data.lesson.satisfaction', LessonSatisfaction::DISLIKE);
        $this->assertEquals([LessonSatisfaction::DISLIKE, '2026-05-12 19:00:00'], [$lesson->fresh()->satisfaction, $lesson->fresh()->satisfaction_responded_at]);
        $this->assertEquals(1, Notification::query()->count());

        // 다시 좋아요로 바꾸면 그때는 알린다
        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200);
        $this->assertEquals(2, Notification::query()->where('type', NotificationType::SATISFACTION_RECEIVED)->count());
        Http::assertSentCount(2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_좋아요나_아쉬워요가_아닌_값으로_응답할_수_없다()
    {
        $lesson = $this->createCompletedLesson();

        $this->respond($lesson, null)->assertStatus(422)->assertJsonValidationErrors('satisfaction');
        $this->respond($lesson, 'GOOD')->assertStatus(422)->assertJsonValidationErrors('satisfaction');
        $this->actingAs($this->user)->json('patch', "/api/lessons/{$lesson->id}/satisfaction", ['satisfaction' => 0])->assertStatus(422)->assertJsonValidationErrors('satisfaction');

        $this->assertNull($lesson->fresh()->satisfaction);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_수업에_응답할_수_없다()
    {
        $lesson = $this->createCompletedLesson([], $this->parkJiyoung);

        $this->getSatisfaction($lesson)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');
        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');

        $this->assertNull($lesson->fresh()->satisfaction);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝나지_않은_수업에_응답할_수_없다()
    {
        $lessons = [
            $this->createLesson(),
            $this->createLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:00:00', 'scheduled_started_at' => '2026-05-12 18:00:00']),
            $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => '2026-05-13 19:00:00']),
        ];

        foreach ($lessons as $lesson) {
            $this->getSatisfaction($lesson)->assertStatus(403)->assertJsonPath('message', '끝난 수업에만 만족도를 남길 수 있어요.');
            $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::KIND], 'review' => '좋았어요'])
                ->assertStatus(403)
                ->assertJsonPath('message', Lesson::NOT_COMPLETED_SATISFACTION_MESSAGE);
            $this->assertNull($lesson->fresh()->satisfaction);
        }

        $this->assertEquals([0, 0, 0], [LessonKeyword::query()->count(), Review::query()->count(), Notification::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_바꾼_뒤에도_예전_센터_수업에_응답할_수_있다()
    {
        // 예전 대화의 수업 종료 카드가 남아 있어 응답할 수 있다
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $lesson = $this->createCompletedLesson([], $seolleungCenterUser);

        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200);

        $this->assertEquals(LessonSatisfaction::LIKE, $lesson->fresh()->satisfaction);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 명부에서_지워진_회원에게는_트레이너_프로필_보기를_두지_않는다()
    {
        $lesson = $this->createCompletedLesson();
        $lesson->centerUser->delete();

        $this->assertEquals(0, $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200)->json('data.is_trainer_viewable'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터에서_볼_수_없는_트레이너면_트레이너_프로필_보기를_두지_않는다()
    {
        // 응답 완료 모달의 [트레이너 프로필 보기]는 트레이너 프로필(GET /api/trainers/{trainer})과 같은 기준으로 둔다
        $lesson = $this->createCompletedLesson([], null, $this->parkJungho);
        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.is_trainer_viewable', 1);

        // 헬스장을 선릉점으로 바꾸면 강남점에만 있는 박정호의 프로필은 볼 수 없다. 응답은 그대로 남긴다
        $this->user->update(['center_id' => $this->seolleung->id]);
        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.is_trainer_viewable', 0);
        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200)->assertJsonPath('data.is_trainer_viewable', 0);
        $this->assertEquals(LessonSatisfaction::LIKE, $lesson->fresh()->satisfaction);

        // 강남점으로 돌아와도 박정호가 퇴사했으면 볼 수 없다
        $this->user->update(['center_id' => $this->gangnam->id]);
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->parkJungho->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.is_trainer_viewable', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너와_대표_화면의_수업에는_회원별_만족도가_없다()
    {
        // 트레이너에게는 누가 어떻게 응답했는지 보이지 않는다 (Figma "회원 프로필에는 이 숫자만 표시돼요.")
        $lesson = $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::DISLIKE, 'satisfaction_responded_at' => '2026-05-12 09:00:00']);

        $data = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        $this->assertArrayNotHasKey('satisfaction', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_좋아요와_키워드를_저장하고_키워드_순서대로_본다()
    {
        $lesson = $this->createCompletedLesson();

        $data = $this->saveSatisfaction($lesson, [
            'satisfaction' => LessonSatisfaction::LIKE,
            'keywords' => [SatisfactionKeyword::FITS_MY_LEVEL, SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE],
        ])->assertStatus(200)->json('data');

        $keywords = [SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::FITS_MY_LEVEL];
        $this->assertEquals([LessonSatisfaction::LIKE, $keywords, null], [$data['lesson']['satisfaction'], $data['keywords'], $data['review']]);
        $this->assertEqualsCanonicalizing($keywords, LessonKeyword::query()->where('lesson_id', $lesson->id)->pluck('keyword')->all());

        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.keywords', $keywords);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_키워드를_다시_골라_저장하고_보내지_않으면_그대로이고_비우면_모두_지운다()
    {
        $lesson = $this->createCompletedLesson();
        $otherLesson = $this->createLikedLesson([SatisfactionKeyword::PROFESSIONAL], $this->parkJiyoung);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL]])->assertStatus(200);
        $kindKeywordId = LessonKeyword::query()->where('lesson_id', $lesson->id)->where('keyword', SatisfactionKeyword::KIND)->value('id');

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::KIND]])
            ->assertStatus(200)
            ->assertJsonPath('data.keywords', [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION]);
        $this->assertEquals(2, LessonKeyword::query()->where('lesson_id', $lesson->id)->count());
        $this->assertEquals($kindKeywordId, LessonKeyword::query()->where('lesson_id', $lesson->id)->where('keyword', SatisfactionKeyword::KIND)->value('id'));

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE])
            ->assertStatus(200)
            ->assertJsonPath('data.keywords', [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => []])->assertStatus(200)->assertJsonPath('data.keywords', []);
        $this->assertEquals([LessonSatisfaction::LIKE, []], [$lesson->fresh()->satisfaction, $lesson->getKeywordValues()]);

        $this->assertEquals([SatisfactionKeyword::PROFESSIONAL], $otherLesson->getKeywordValues());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 앱이_폼으로_보낸_빈_키워드는_저장된_키워드를_모두_지운다()
    {
        $likedLesson = $this->createLikedLesson([SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL]);
        $dislikedLesson = $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE]);
        $saveByForm = fn (Lesson $lesson, array $form) => $this->actingAs($this->user)
            ->withHeaders(['Accept' => 'application/json'])
            ->post("/api/lessons/{$lesson->id}/satisfaction", ['_method' => 'patch', ...$form]);

        $saveByForm($likedLesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => '', 'review' => ''])
            ->assertStatus(200)
            ->assertJsonPath('data.keywords', []);
        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-12 09:00:00', []], [
            $likedLesson->fresh()->satisfaction, $likedLesson->fresh()->satisfaction_responded_at, $likedLesson->getKeywordValues(),
        ]);

        $saveByForm($dislikedLesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'keywords' => '', 'review' => ''])
            ->assertStatus(200)
            ->assertJsonPath('data.keywords', []);
        $this->assertEquals([LessonSatisfaction::DISLIKE, []], [$dislikedLesson->fresh()->satisfaction, $dislikedLesson->getKeywordValues()]);
        $this->assertEquals(0, LessonKeyword::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_아쉬워요로_바꾸면_고른_키워드를_모두_지운다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE])
            ->assertStatus(200)
            ->assertJsonPath('data.lesson.satisfaction', LessonSatisfaction::DISLIKE)
            ->assertJsonPath('data.keywords', []);
        $this->assertEquals(0, LessonKeyword::query()->count());

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'keywords' => []])->assertStatus(200)->assertJsonPath('data.keywords', []);
        $this->assertEquals(LessonSatisfaction::DISLIKE, $lesson->fresh()->satisfaction);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_아쉬워요에_키워드를_고를_수_없다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'keywords' => [SatisfactionKeyword::PROFESSIONAL], 'review' => '아쉬웠어요'])
            ->assertStatus(422)
            ->assertJsonPath('errors.keywords', [LessonSatisfactionRequest::DISLIKE_KEYWORDS_MESSAGE]);

        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-12 09:00:00', [SatisfactionKeyword::KIND]], [
            $lesson->fresh()->satisfaction, $lesson->fresh()->satisfaction_responded_at, $lesson->getKeywordValues(),
        ]);
        $this->assertEquals([0, 0], [Review::query()->count(), Notification::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_없는_키워드나_같은_키워드를_두_번_고를_수_없다()
    {
        $lesson = $this->createCompletedLesson();
        $save = fn (mixed $keywords) => $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => $keywords])->assertStatus(422);

        $save(['GOOD'])->assertJsonValidationErrors(['keywords.0' => '선택한 키워드가 올바르지 않습니다.']);
        $save([SatisfactionKeyword::KIND, SatisfactionKeyword::KIND])->assertJsonValidationErrors(['keywords.1' => '키워드에 중복된 값이 있습니다.']);
        $save(SatisfactionKeyword::KIND)->assertJsonValidationErrors(['keywords' => '키워드는 배열이어야 합니다.']);
        $save([0])->assertJsonValidationErrors('keywords.0');

        $this->assertEquals([null, 0], [$lesson->fresh()->satisfaction, LessonKeyword::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_키워드만_바꾸면_응답_시각이_그대로이고_트레이너에게_알리지_않는다()
    {
        $this->fakeFcm();
        PushToken::factory()->for($this->kimMinsu, 'account')->create();
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::PROFESSIONAL]])->assertStatus(200);

        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-12 09:00:00', [SatisfactionKeyword::PROFESSIONAL]], [
            $lesson->fresh()->satisfaction, $lesson->fresh()->satisfaction_responded_at, $lesson->getKeywordValues(),
        ]);
        $this->assertEquals(0, Notification::query()->count());
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_후기를_새로_남기면_후기_등록_알림만_간다()
    {
        $this->fakeFcm();
        $pushToken = PushToken::factory()->for($this->kimMinsu, 'account')->create();
        $lesson = $this->createCompletedLesson();

        $data = $this->saveSatisfaction($lesson, [
            'satisfaction' => LessonSatisfaction::LIKE,
            'keywords' => [SatisfactionKeyword::POSTURE_CARE],
            'review' => '자세를 꼼꼼하게 봐주셨어요.',
        ])->assertStatus(200)->json('data');

        $review = Review::query()->sole();
        $this->assertEquals([$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, $lesson->id, '자세를 꼼꼼하게 봐주셨어요.', null, 0], [
            $review->center_id, $review->center_user_id, $review->trainer_id, $review->lesson_id, $review->content, $review->reply, $review->is_private,
        ]);
        $this->assertEquals([$review->id, '자세를 꼼꼼하게 봐주셨어요.', [SatisfactionKeyword::POSTURE_CARE]], [$data['review']['id'], $data['review']['content'], $data['keywords']]);
        $this->assertEquals([LessonSatisfaction::LIKE, '2026-05-12 18:50:00'], [$lesson->fresh()->satisfaction, $lesson->fresh()->satisfaction_responded_at]);

        $notification = Notification::query()->sole();
        $this->assertTrue($notification->account->is($this->kimMinsu));
        $this->assertEquals([NotificationType::REVIEW_CREATED, '이지훈', '후기를 남겼어요', $review->getMorphClass(), $review->id], [
            $notification->type, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id,
        ]);
        $this->assertEquals('/trainer/mypage/reviews', $this->getSentMessages()[$pushToken->token]['data']['url']);
        Http::assertSentCount(1);

        $dislikedLesson = $this->createCompletedLesson();
        $this->saveSatisfaction($dislikedLesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'review' => '시간을 자주 바꾸셨어요.'])->assertStatus(200);
        $this->assertEquals([2, 0], [
            Notification::query()->where('type', NotificationType::REVIEW_CREATED)->count(),
            Notification::query()->where('type', NotificationType::SATISFACTION_RECEIVED)->count(),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남긴_후기를_고칠_수_있고_답글과_나만_보기는_그대로다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);
        $review = Review::factory()->for($lesson)->create(['content' => '좋았어요', 'reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00', 'is_private' => 1]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => '자세를 꼼꼼하게 봐주셨어요.'])
            ->assertStatus(200)
            ->assertJsonPath('data.review.id', $review->id)
            ->assertJsonPath('data.review.content', '자세를 꼼꼼하게 봐주셨어요.')
            ->assertJsonMissingPath('data.review.is_private');

        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.review.reply', '감사합니다!')->assertJsonMissingPath('data.review.is_private');

        $review->refresh();
        $this->assertEquals(['자세를 꼼꼼하게 봐주셨어요.', '감사합니다!', '2026-05-12 10:00:00', 1], [$review->content, $review->reply, $review->replied_at, $review->is_private]);
        $this->assertEquals(1, Review::query()->count());
        $this->assertEquals([SatisfactionKeyword::KIND], $lesson->getKeywordValues());
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_후기를_비워_보내면_남긴_후기를_지우고_신고_기록은_남긴다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);
        $review = Review::factory()->for($lesson)->create();
        ReviewReport::query()->create(['review_id' => $review->id, 'user_id' => $this->other->id]);
        $otherReview = Review::factory()->for($this->createLikedLesson([], $this->parkJiyoung))->create();
        ReviewReport::query()->create(['review_id' => $otherReview->id, 'user_id' => $this->user->id]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => null])->assertStatus(200)->assertJsonPath('data.review', null);

        $this->assertModelMissing($review);
        $this->assertEquals([[$otherReview->id], [null, $otherReview->id]], [Review::query()->pluck('id')->all(), ReviewReport::query()->orderBy('id')->pluck('review_id')->all()]);
        $this->assertEquals([LessonSatisfaction::LIKE, [SatisfactionKeyword::KIND]], [$lesson->fresh()->satisfaction, $lesson->getKeywordValues()]);
        $this->assertEquals(0, Notification::query()->count());

        $rewritten = Review::factory()->for($lesson)->create();
        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => ''])->assertStatus(200)->assertJsonPath('data.review', null);
        $this->assertModelMissing($rewritten);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => null])->assertStatus(200);
        $this->assertEquals([$otherReview->id], Review::query()->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_후기를_보내지_않으면_남긴_후기는_그대로다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);
        $review = Review::factory()->for($lesson)->create(['content' => '좋았어요']);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE])
            ->assertStatus(200)
            ->assertJsonPath('data.review.id', $review->id)
            ->assertJsonPath('data.review.content', '좋았어요');

        $this->assertEquals('좋았어요', $review->fresh()->content);
        $this->getSatisfaction($lesson)->assertStatus(200)->assertJsonPath('data.review.content', '좋았어요');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_500자보다_긴_후기를_남길_수_없다()
    {
        $lesson = $this->createLikedLesson([SatisfactionKeyword::KIND]);
        $review = Review::factory()->for($lesson)->create(['content' => '좋았어요']);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'keywords' => [], 'review' => str_repeat('가', Review::MAX_LENGTH + 1)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['review' => '후기는 500자를 초과할 수 없습니다.']);

        $this->assertEquals([LessonSatisfaction::LIKE, [SatisfactionKeyword::KIND], '좋았어요'], [$lesson->fresh()->satisfaction, $lesson->getKeywordValues(), $review->fresh()->content]);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => str_repeat('가', Review::MAX_LENGTH)])->assertStatus(200);
        $this->assertEquals(Review::MAX_LENGTH, mb_strlen($review->fresh()->content));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_후기_없이_좋아요로_바꾸면_수업_만족도_알림이_한_번만_간다()
    {
        $lesson = $this->createCompletedLesson();
        $data = ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::KIND]];

        $this->saveSatisfaction($lesson, $data)->assertStatus(200);
        $this->saveSatisfaction($lesson, $data)->assertStatus(200);

        $notification = Notification::query()->sole();
        $this->assertEquals([NotificationType::SATISFACTION_RECEIVED, '수업 만족도', '회원의 수업 만족도 응답이 도착했어요.', $lesson->getMorphClass(), $lesson->id], [
            $notification->type, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id,
        ]);

        $dislikedLesson = $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::DISLIKE, 'satisfaction_responded_at' => '2026-05-12 09:00:00']);
        Review::factory()->for($dislikedLesson)->create(['content' => '아쉬웠어요']);
        $this->saveSatisfaction($dislikedLesson, ['satisfaction' => LessonSatisfaction::LIKE, 'review' => '다시 보니 좋았어요'])->assertStatus(200);

        $this->assertEquals([2, 0], [
            Notification::query()->where('type', NotificationType::SATISFACTION_RECEIVED)->count(),
            Notification::query()->where('type', NotificationType::REVIEW_CREATED)->count(),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_수업에_키워드와_후기를_남길_수_없다()
    {
        $lesson = $this->createCompletedLesson([], $this->parkJiyoung);

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'keywords' => [SatisfactionKeyword::KIND], 'review' => '좋았어요'])
            ->assertStatus(403)
            ->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);

        $reviewedLesson = $this->createLikedLesson([SatisfactionKeyword::PROFESSIONAL], $this->parkJiyoung);
        $review = Review::factory()->for($reviewedLesson)->create(['content' => '박지영 후기']);
        $this->saveSatisfaction($reviewedLesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'review' => null])
            ->assertStatus(403)
            ->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);

        $this->assertEquals([null, []], [$lesson->fresh()->satisfaction, $lesson->getKeywordValues()]);
        $this->assertEquals([LessonSatisfaction::LIKE, [SatisfactionKeyword::PROFESSIONAL], '박지영 후기'], [$reviewedLesson->fresh()->satisfaction, $reviewedLesson->getKeywordValues(), $review->fresh()->content]);
        $this->assertEquals([1, 0], [Review::query()->count(), Notification::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_만족한_회원_수와_신규_좋아요_수를_조회할_수_있다()
    {
        // 이지훈은 두 번, 박지영은 한 번 좋아요라 만족한 회원 2명. 아쉬워요와 다른 트레이너 좋아요는 세지 않는다
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-10 09:00:00']);
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-11 09:00:00']);
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 09:00:00'], $this->parkJiyoung);
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::DISLIKE, 'satisfaction_responded_at' => '2026-05-12 10:00:00'], $this->parkJiyoung);
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 10:00:00'], null, $this->parkJungho);

        // 회원 만족도 화면을 연 적이 없으면 지금까지 들어온 좋아요가 모두 신규다
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', 2)
            ->assertJsonPath('data.new_count', 3);

        // 화면을 열면 신규가 0 이 되고, 그 뒤 들어온 좋아요만 신규로 센다
        $this->json('patch', '/api/trainer/satisfaction/check')->assertStatus(200);
        $this->assertEquals('2026-05-12 18:50:00', $this->kimMinsu->trainerProfile->fresh()->satisfaction_checked_at);
        $this->json('get', '/api/trainer/satisfaction')->assertJsonPath('data.new_count', 0);

        // 박지영이 다른 수업에 다시 좋아요: 만족한 회원은 그대로 2명이고 신규는 1
        $this->travel(5)->minutes();
        $this->respond($this->createCompletedLesson([], $this->parkJiyoung), LessonSatisfaction::LIKE, $this->other)->assertStatus(200);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/satisfaction')
            ->assertJsonPath('data.satisfied_user_count', 2)
            ->assertJsonPath('data.new_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 끝난_수업이_아니게_된_수업의_좋아요는_만족한_회원_수와_신규에_세지_않는다()
    {
        // 관리자가 끝난 수업을 취소나 진행 중으로 되돌리면 응답 칸은 남지만 회원은 그 응답을 바꿀 수 없다. 박지영의 두 좋아요는 세지 않는다
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 09:00:00']);
        $this->createCompletedLesson(['status' => LessonStatus::CANCELED, 'satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 09:10:00'], $this->parkJiyoung);
        $this->createCompletedLesson(['status' => LessonStatus::IN_PROGRESS, 'ended_at' => null, 'satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-12 09:20:00'], $this->parkJiyoung);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', 1)
            ->assertJsonPath('data.new_count', 1);

        // 회원 트레이너 프로필의 만족한 회원 수도 같은 기준이다
        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_키워드마다_고른_회원_수를_모두_조회할_수_있다()
    {
        $this->createLikedLesson([SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL]);
        $this->createLikedLesson([SatisfactionKeyword::FITS_MY_LEVEL]);
        $this->createLikedLesson([SatisfactionKeyword::FITS_MY_LEVEL], $this->parkJiyoung);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.keyword_counts', self::toKeywordCounts([
                SatisfactionKeyword::FITS_MY_LEVEL => 2,
                SatisfactionKeyword::CLEAR_EXPLANATION => 1,
                SatisfactionKeyword::KIND => 0,
                SatisfactionKeyword::PROFESSIONAL => 0,
                SatisfactionKeyword::POSTURE_CARE => 0,
            ]));

        $this->actingAs($this->parkJungho)->json('get', '/api/trainer/satisfaction')
            ->assertStatus(200)
            ->assertJsonPath('data.keyword_counts', self::toKeywordCounts(array_fill_keys(SatisfactionKeyword::getValues(), 0)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_프로필에는_고른_회원이_많은_키워드가_3개까지_보인다()
    {
        $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::FITS_MY_LEVEL]);
        $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE]);
        $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE]);
        $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::CLEAR_EXPLANATION], $this->parkJiyoung);
        $withdrawn = $this->createCenterUser($this->gangnam->id, '최우진');
        $this->createLikedLesson([SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::PROFESSIONAL], $withdrawn);
        $withdrawn->user->delete();
        $withdrawn->delete();

        $this->createLikedLesson([SatisfactionKeyword::KIND], $this->parkJiyoung, null, ['status' => LessonStatus::CANCELED]);
        $this->createLikedLesson([SatisfactionKeyword::KIND], $this->parkJiyoung, null, ['satisfaction' => LessonSatisfaction::DISLIKE]);
        $this->createLikedLesson([SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL], null, $this->parkJungho);

        $topKeywords = self::toKeywordCounts([
            SatisfactionKeyword::POSTURE_CARE => 3,
            SatisfactionKeyword::CLEAR_EXPLANATION => 2,
            SatisfactionKeyword::PROFESSIONAL => 1,
        ]);

        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")->assertStatus(200)->assertJsonPath('data.top_keywords', $topKeywords);
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/profile')->assertStatus(200)->assertJsonPath('data.top_keywords', $topKeywords);

        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->parkJungho->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.top_keywords', self::toKeywordCounts([SatisfactionKeyword::KIND => 1, SatisfactionKeyword::PROFESSIONAL => 1]));

        $rows = collect($this->json('get', '/api/trainers')->assertStatus(200)->json('data'));
        $this->assertEqualsCanonicalizing([$this->kimMinsu->id, $this->parkJungho->id], $rows->pluck('id')->all());
        $rows->each(fn (array $row) => $this->assertArrayNotHasKey('top_keywords', $row));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 키워드를_고른_회원이_없는_트레이너_프로필의_많이_고른_키워드는_비어_있다()
    {
        $this->createLikedLesson([]);

        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.satisfied_user_count', 1)
            ->assertJsonPath('data.top_keywords', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_회원_만족도_API를_쓸_수_없다()
    {
        $this->actingAs($this->user)->json('get', '/api/trainer/satisfaction')->assertStatus(401);
        $this->actingAs($this->user)->json('patch', '/api/trainer/satisfaction/check')->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 아쉬워요_의견은_회원에게만_돌려주고_좋아요로_바꾸면_지운다()
    {
        $lesson = $this->createCompletedLesson();

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'opinion' => '시간이 자주 바뀌었어요'])
            ->assertStatus(200)->assertJsonPath('data.opinion', '시간이 자주 바뀌었어요');
        // 같은 응답에서 글만 고쳐도 저장한다. opinion 을 보내지 않는 예전 화면은 지우지 않는다
        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::DISLIKE, 'opinion' => '준비 시간이 더 필요해요'])->assertStatus(200);
        $this->respond($lesson, LessonSatisfaction::DISLIKE)->assertStatus(200)->assertJsonPath('data.opinion', '준비 시간이 더 필요해요');
        $this->assertArrayNotHasKey('satisfaction_opinion', $lesson->fresh()->toArray());

        $this->respond($lesson, LessonSatisfaction::LIKE)->assertStatus(200)->assertJsonPath('data.opinion', null);
    }

    public function test_member_can_send_private_opinion_with_like(): void
    {
        $lesson = $this->createCompletedLesson();

        $this->saveSatisfaction($lesson, ['satisfaction' => LessonSatisfaction::LIKE, 'opinion' => '샤워실이 좁아요'])
            ->assertStatus(200)->assertJsonPath('data.opinion', '샤워실이 좁아요');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_트레이너별_만족도를_회원마다_마지막_응답으로_센다()
    {
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-01 09:00:00']);
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::DISLIKE, 'satisfaction_responded_at' => '2026-05-02 09:00:00', 'satisfaction_opinion' => '아쉬웠어요']);
        $center = Center::query()->findOrFail($this->kimMinsu->center_id);

        $data = $this->actingAs($center->owner)->json('get', '/api/owner/center-trainers/satisfaction')->assertStatus(200)->json('data');

        $this->assertEquals([1, 0, 1], [$data['respondent_count'], $data['satisfied_count'], $data['dissatisfied_count']]);
        $row = collect($data['trainers'])->firstWhere('name', '김민수');
        $this->assertEquals([0, 1, ['아쉬웠어요']], [$row['satisfied_count'], $row['dissatisfied_count'], $row['opinions']]);

        $otherCenter = Center::factory()->create();
        $otherCenter->owner->update(['center_id' => $otherCenter->id]);
        $this->actingAs($otherCenter->owner)->json('get', '/api/owner/center-trainers/satisfaction')->assertJsonPath('data.respondent_count', 0);

        // 마지막 응답이 좋아요면 지난 아쉬운 점은 보이지 않는다
        $this->createCompletedLesson(['satisfaction' => LessonSatisfaction::LIKE, 'satisfaction_responded_at' => '2026-05-03 09:00:00']);
        $data = $this->actingAs($center->owner)->json('get', '/api/owner/center-trainers/satisfaction')->json('data');
        $row = collect($data['trainers'])->firstWhere('name', '김민수');
        $this->assertEquals([1, 0, []], [$row['satisfied_count'], $row['dissatisfied_count'], $row['opinions']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_트레이너의_상세를_본다()
    {
        Carbon::setTestNow('2026-05-12 12:00:00');
        $center = Center::query()->findOrFail($this->kimMinsu->center_id);
        $centerTrainer = CenterTrainer::query()->where('center_id', $center->id)->where('trainer_id', $this->kimMinsu->id)->firstOrFail();
        $this->kimMinsu->trainerProfile()->updateOrCreate([], ['specialties' => ['REHAB'], 'career_started_year' => 2019]);
        Availability::query()->where('trainer_id', $this->kimMinsu->id)->delete();
        Availability::query()->create([
            'trainer_id' => $this->kimMinsu->id, 'center_id' => $center->id, 'day' => Weekday::of(today()), 'repeat_type' => AvailabilityRepeat::WEEKLY,
            'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 60, 'started_on' => '2026-05-05', 'ended_on' => '2026-06-30',
        ]);
        Lesson::query()->where('trainer_id', $this->kimMinsu->id)->delete();
        $this->createCompletedLesson();
        $this->createCompletedLesson(['scheduled_started_at' => '2026-05-12 15:00:00', 'status' => LessonStatus::SCHEDULED, 'started_at' => null, 'ended_at' => null]);

        $this->actingAs($center->owner)->json('get', "/api/owner/center-trainers/{$centerTrainer->id}")->assertStatus(200)->assertJsonPath('data', [
            'specialties' => ['REHAB'],
            'career_years' => 8,
            'work_hours' => [['start_time' => '09:00', 'end_time' => '13:00']],
            'completed_count' => 1,
            'scheduled_count' => 1,
        ]);

        $otherCenter = Center::factory()->create();
        $otherCenter->owner->update(['center_id' => $otherCenter->id]);
        $this->actingAs($otherCenter->owner)->json('get', "/api/owner/center-trainers/{$centerTrainer->id}")->assertJsonPath('message', '자기 센터 트레이너만 관리할 수 있습니다.');
    }
}
