<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\ReviewReport;
use App\Models\Trainer;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 06 트레이너 프로필과 리뷰의 리뷰: 회원 리뷰 전체보기와 프로필 최근 리뷰, 트레이너 리뷰 관리(요약, 분류 탭, 답글, 나만 보기), 관리자 리뷰.
 */
class ReviewsTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $leeJiwon;

    // 로그인한 회원 이지훈의 강남점 명부 행
    private CenterUser $leeJihoon;

    private CenterUser $leeDoyoon;

    private CenterUser $parkJiyoung;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->leeDoyoon = $this->createCenterUser($this->gangnam->id, '이도윤');
        $this->parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
    }

    private function getUserReviews(Trainer $trainer, array $data = [])
    {
        return $this->actingAs($this->user)->json('get', "/api/trainers/{$trainer->id}/reviews", $data);
    }

    private function getTrainerReviews(array $data = [], ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', '/api/trainer/reviews', ['per_page' => 50, ...$data]);
    }

    private function getSummary(?Trainer $trainer = null): array
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', '/api/trainer/reviews/summary')->assertStatus(200)->json('data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너의_리뷰_목록을_조회할_수_있다()
    {
        // 김민수가 받은 리뷰 셋 (선릉점 리뷰 포함, 최근 것부터). 이지원 리뷰는 나오지 않는다
        $oldReview = $this->createReview($this->kimMinsu, $this->leeJihoon, ['created_at' => '2026-05-01 12:00:00']);
        $seolleungCenterUser = $this->createCenterUser($this->seolleung->id, '정태우');
        $seolleungReview = $this->createReview($this->kimMinsu, $seolleungCenterUser, ['created_at' => '2026-05-05 12:00:00']);
        $recentReview = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-10 12:00:00']);
        $this->createReview($this->leeJiwon, $this->leeJihoon);

        $response = $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('meta.total', 3);
        $this->assertEquals([$recentReview->id, $seolleungReview->id, $oldReview->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals($seolleungReview->center_id, $this->seolleung->id);

        // 프로필 최근 리뷰는 2개
        $this->getUserReviews($this->kimMinsu, ['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);

        // 회원 경로에는 답글과 나만 보기 값이 같이 나간다 (리뷰 카드는 답글을 그리지 않는다)
        $this->assertArrayHasKey('reply', $response->json('data.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_나만_보기_리뷰를_볼_수_없다()
    {
        $public = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $this->createReview($this->kimMinsu, $this->parkJiyoung, ['is_private' => 1]);

        $response = $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('meta.total', 1);
        $this->assertEquals([$public->id], collect($response->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_트레이너의_리뷰를_조회할_수_없다()
    {
        $jungDoyun = $this->createTrainer('정도윤', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->createReview($jungDoyun, $this->createCenterUser($this->seolleung->id, '정태우'));

        $this->getUserReviews($jungDoyun)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');

        // 휴직 트레이너도 이어지지 않았으면 볼 수 없다 (트레이너 프로필 조회와 같은 조건)
        $noSumin = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $this->getUserReviews($noSumin)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_가린_작성자_이름을_조회할_수_있다()
    {
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-10 12:00:00']);
        // 탈퇴하고 명부에서도 지워진 회원의 리뷰
        $withdrawn = $this->createCenterUser($this->gangnam->id, '박민지');
        $this->createReview($this->kimMinsu, $withdrawn, ['created_at' => '2026-05-09 12:00:00']);
        $withdrawn->user->delete();
        $withdrawn->delete();
        // 한 글자 이름
        $this->createReview($this->kimMinsu, $this->createCenterUser($this->gangnam->id, '현'), ['created_at' => '2026-05-08 12:00:00']);

        $names = collect($this->getUserReviews($this->kimMinsu)->assertStatus(200)->json('data'))->pluck('author_name')->all();

        $this->assertEquals(['이○○', '박○○', '○'], $names);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회차를_조회할_수_있다()
    {
        $ptTicket = PtTicket::factory()->for($this->leeDoyoon)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_count' => 10]);
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create(['round' => 8]);
        Review::factory()->create(['lesson_id' => $lesson->id]);

        $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('data.0.round', 8);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 리뷰_데이터에는_별점과_태그가_없다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);

        $rows = [
            $this->getUserReviews($this->kimMinsu)->assertStatus(200)->json('data.0'),
            $this->getTrainerReviews()->assertStatus(200)->json('data.0'),
            $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/reviews/{$review->id}")->assertStatus(200)->json('data'),
        ];

        foreach ($rows as $row) {
            $this->assertEquals($review->id, $row['id']);
            $this->assertArrayNotHasKey('rating', $row);
            $this->assertArrayNotHasKey('tags', $row);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_숨긴_후기도_관리자가_비공개로_확정하면_다시_공개할_수_없다()
    {
        $review = Review::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_id' => $this->gangnam->id, 'center_user_id' => $this->leeJihoon->id, 'is_private' => 1]);

        // 목록 토글로 켜도 관리자 비공개가 된다
        $this->actingAs($this->admin, 'admin')->json('patch', '/api/admin/update', ['model_url' => "/api/admin/reviews/{$review->id}", 'is_private' => 1])->assertStatus(200);
        $this->assertSame(1, (int) $review->refresh()->hidden_by_admin);
        $review->forceFill(['hidden_by_admin' => 0])->saveQuietly();

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/reviews/{$review->id}", ['hidden_by_admin' => 1])
            ->assertStatus(200)->assertJsonPath('data.hidden_by_admin', 1)->assertJsonPath('data.content', $review->content);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 0])->assertStatus(403);
        $this->assertSame(1, (int) $review->refresh()->is_private);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_리뷰_목록에는_나만_보기_값을_내보내지_않는다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);

        $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('data.0.id', $review->id)->assertJsonMissingPath('data.0.is_private');
        $this->getTrainerReviews()->assertStatus(200)->assertJsonPath('data.0.id', $review->id)->assertJsonPath('data.0.is_private', 0);
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/reviews/{$review->id}")->assertStatus(200)->assertJsonPath('data.is_private', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_내가_쓴_리뷰인지_조회할_수_있다()
    {
        $mine = $this->createReview($this->kimMinsu, $this->leeJihoon, ['created_at' => '2026-05-10 12:00:00']);
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-09 12:00:00']);
        // 다른 센터 명부 행으로 쓴 리뷰도 내 계정이 쓴 리뷰다
        $seolleungMine = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createReview($this->kimMinsu, $seolleungMine, ['created_at' => '2026-05-08 12:00:00']);

        $rows = $this->getUserReviews($this->kimMinsu)->assertStatus(200)->json('data');
        $this->assertEquals([$mine->id, 1], [$rows[0]['id'], $rows[0]['is_mine']]);
        $this->assertEquals([0, 1], [$rows[1]['is_mine'], $rows[2]['is_mine']]);

        // 트레이너 경로에는 나가지 않는다
        $this->assertArrayNotHasKey('is_mine', $this->getTrainerReviews()->assertStatus(200)->json('data.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_리뷰를_지울_수_없다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['content' => '이도윤 후기']);

        $this->actingAs($this->user)->json('delete', "/api/reviews/{$review->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', Review::NOT_MY_WRITTEN_REVIEW_MESSAGE);

        $this->assertEquals('이도윤 후기', $review->fresh()->content);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_내가_쓴_리뷰를_지울_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon);
        $other = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        // 다른 회원이 신고한 기록도 같이 지워진다
        ReviewReport::query()->create(['review_id' => $review->id, 'user_id' => $this->parkJiyoung->user_id]);
        ReviewReport::query()->create(['review_id' => $other->id, 'user_id' => $this->parkJiyoung->user_id]);

        $this->actingAs($this->user)->json('delete', "/api/reviews/{$review->id}")->assertStatus(200);

        $this->assertNull($review->fresh());
        // 지운 후기의 신고는 기록으로 남는다
        $this->assertEquals([null, $other->id], ReviewReport::query()->orderBy('id')->pluck('review_id')->all());
        $this->assertFalse($review->lesson->review()->exists());
        $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('meta.total', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_리뷰를_신고할_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);

        $this->actingAs($this->user)->json('post', "/api/reviews/{$review->id}/reports")->assertStatus(200);
        $this->assertEquals([[$review->id, $this->user->id]], ReviewReport::query()->get()->map(fn (ReviewReport $report) => [$report->review_id, $report->user_id])->all());

        // 같은 리뷰는 한 번만 신고한다
        $this->json('post', "/api/reviews/{$review->id}/reports")
            ->assertStatus(403)
            ->assertJsonPath('message', ReviewReport::ALREADY_REPORTED_MESSAGE);

        // 다른 회원은 따로 신고한다
        $this->actingAs($this->parkJiyoung->user)->json('post', "/api/reviews/{$review->id}/reports")->assertStatus(200);
        $this->assertEquals(2, $review->reports()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_내가_쓴_리뷰와_볼_수_없는_리뷰를_신고할_수_없다()
    {
        $mine = $this->createReview($this->kimMinsu, $this->leeJihoon);
        $private = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['is_private' => 1]);
        $jungDoyun = $this->createTrainer('정도윤', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $otherCenter = $this->createReview($jungDoyun, $this->createCenterUser($this->seolleung->id, '정태우'));

        $this->actingAs($this->user);
        $this->json('post', "/api/reviews/{$mine->id}/reports")->assertStatus(403)->assertJsonPath('message', Review::MY_REVIEW_REPORT_MESSAGE);
        $this->json('post', "/api/reviews/{$private->id}/reports")->assertStatus(403)->assertJsonPath('message', '신고할 수 없는 리뷰입니다.');
        $this->json('post', "/api/reviews/{$otherCenter->id}/reports")->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');

        $this->assertEquals(0, ReviewReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_신고된_리뷰를_거르고_신고_수를_볼_수_있다()
    {
        // 신고 수 정렬이 만든 순서(작성일, 만든 순서와 반대)를 보려고 신고 없는 리뷰를 먼저, 최근에 만든다
        $clean = $this->createReview($this->kimMinsu, $this->parkJiyoung, ['created_at' => '2026-05-10 12:00:00']);
        $reported = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-09 12:00:00']);
        ReviewReport::query()->create(['review_id' => $reported->id, 'user_id' => $this->user->id]);
        ReviewReport::query()->create(['review_id' => $reported->id, 'user_id' => $this->parkJiyoung->user_id]);

        $this->actingAs($this->admin, 'admin');
        $rows = collect($this->json('get', '/api/admin/reviews')->assertStatus(200)->json('data'))->keyBy('id');
        $this->assertEquals([2, 0], [$rows[$reported->id]['report_count'], $rows[$clean->id]['report_count']]);

        $idsOf = fn (array $data) => collect($this->json('get', '/api/admin/reviews', $data)->assertStatus(200)->json('data'))->pluck('id')->all();
        $this->assertEquals([$reported->id], $idsOf(['is_reported' => 1]));
        $this->assertEquals([$clean->id], $idsOf(['is_reported' => 0]));
        $this->assertEquals([$reported->id, $clean->id], $idsOf(['order_by' => 'report_count', 'order_direction' => 'desc']));

        $this->json('get', "/api/admin/reviews/{$reported->id}")->assertStatus(200)->assertJsonPath('data.report_count', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_신고_수는_트레이너_신고도_같이_센다()
    {
        // 트레이너 신고는 회원 신고와 같은 표에 쌓여 신고 수, 신고 거르기에 같이 들어간다 (사용자 지시 12-02)
        $clean = $this->createReview($this->kimMinsu, $this->parkJiyoung);
        $trainerReported = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $bothReported = $this->createReview($this->kimMinsu, $this->leeJihoon);
        ReviewReport::query()->create(['review_id' => $trainerReported->id, 'trainer_id' => $this->kimMinsu->id]);
        ReviewReport::query()->create(['review_id' => $bothReported->id, 'trainer_id' => $this->kimMinsu->id]);
        ReviewReport::query()->create(['review_id' => $bothReported->id, 'user_id' => $this->parkJiyoung->user_id]);

        $this->actingAs($this->admin, 'admin');
        $rows = collect($this->json('get', '/api/admin/reviews')->assertStatus(200)->json('data'))->keyBy('id');
        $this->assertEquals([0, 1, 2], [$rows[$clean->id]['report_count'], $rows[$trainerReported->id]['report_count'], $rows[$bothReported->id]['report_count']]);
        $this->assertEqualsCanonicalizing([$trainerReported->id, $bothReported->id], collect($this->json('get', '/api/admin/reviews', ['is_reported' => 1])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_받은_리뷰_목록을_조회할_수_있다()
    {
        // 모든 센터 리뷰와 나만 보기도 나온다. 다른 트레이너 리뷰는 나오지 않는다
        $private = $this->createReview($this->kimMinsu, $this->parkJiyoung, ['is_private' => 1, 'created_at' => '2026-04-27 12:00:00']);
        $seolleungReview = $this->createReview($this->kimMinsu, $this->createCenterUser($this->seolleung->id, '정태우'), ['created_at' => '2026-05-01 12:00:00']);
        $recent = $this->createReview($this->kimMinsu, $this->leeJihoon, ['created_at' => '2026-05-10 12:00:00']);
        $this->createReview($this->leeJiwon, $this->leeJihoon);

        $response = $this->getTrainerReviews()->assertStatus(200)->assertJsonPath('meta.total', 3);
        $this->assertEquals([$recent->id, $seolleungReview->id, $private->id], collect($response->json('data'))->pluck('id')->all());

        // 내 프로필 최근 리뷰는 per_page 2 이고 meta.total 이 "리뷰 N개" 다
        $this->getTrainerReviews(['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);

        // 지금 센터가 없어도 받은 리뷰를 본다
        $this->kimMinsu->update(['center_id' => null]);
        $this->getTrainerReviews()->assertStatus(200)->assertJsonPath('meta.total', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_분류_탭으로_리뷰를_거를_수_있다()
    {
        $waiting = $this->createReview($this->kimMinsu, $this->leeJihoon);
        $replied = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);
        $private = $this->createReview($this->kimMinsu, $this->parkJiyoung, ['is_private' => 1]);

        $idsOf = fn (string $tab) => collect($this->getTrainerReviews(['tab' => $tab])->assertStatus(200)->json('data'))->pluck('id')->sort()->values()->all();

        // 나만 보기 리뷰도 답글이 없으면 답글 대기다
        $this->assertEquals([$waiting->id, $private->id], $idsOf('waiting'));
        $this->assertEquals([$replied->id], $idsOf('replied'));
        $this->assertEquals([$private->id], $idsOf('private'));

        $this->getTrainerReviews(['tab' => 'ALL'])->assertStatus(422)->assertJsonValidationErrors('tab');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_리뷰_관리_API를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->actingAs($this->user)->json('get', '/api/trainer/reviews')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        // 트레이너 리뷰 신고도 같다. 회원은 회원 경로(POST /api/reviews/{review}/reports)로 신고한다
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $this->actingAs($this->user)->json('post', "/api/trainer/reviews/{$review->id}/reports")->assertStatus(401);
        $this->assertEquals(0, ReviewReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_받은_리뷰를_신고할_수_있다()
    {
        // 트레이너앱 리뷰 카드 점 세 개 메뉴의 신고하기 (사용자 지시 12-02 Apple 1.2 심사 대응). 나만 보기 리뷰도 트레이너에게 보여서 신고한다
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $private = $this->createReview($this->kimMinsu, $this->parkJiyoung, ['is_private' => 1]);

        $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/reviews/{$review->id}/reports")->assertStatus(200);
        $this->json('post', "/api/trainer/reviews/{$private->id}/reports")->assertStatus(200);

        // 신고한 사람 칸은 트레이너만 채운다
        $this->assertEquals(
            [[$review->id, null, $this->kimMinsu->id], [$private->id, null, $this->kimMinsu->id]],
            ReviewReport::query()->orderBy('id')->get()->map(fn (ReviewReport $report) => [$report->review_id, $report->user_id, $report->trainer_id])->all(),
        );

        // 같은 리뷰는 한 번만 신고한다
        $this->json('post', "/api/trainer/reviews/{$review->id}/reports")
            ->assertStatus(403)
            ->assertJsonPath('message', ReviewReport::ALREADY_REPORTED_MESSAGE);

        // 트레이너가 신고한 리뷰도 회원은 따로 신고한다 (unique 가 서로의 행을 막지 않는다)
        $this->actingAs($this->user)->json('post', "/api/reviews/{$review->id}/reports")->assertStatus(200);
        $this->assertEquals(2, $review->reports()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너가_받은_리뷰를_신고할_수_없다()
    {
        $review = $this->createReview($this->leeJiwon, $this->leeJihoon);

        $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/reviews/{$review->id}/reports")
            ->assertStatus(403)
            ->assertJsonPath('message', '내가 받은 리뷰만 관리할 수 있습니다.');

        $this->assertEquals(0, ReviewReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_신고한_리뷰를_지워도_신고_기록은_남는다()
    {
        // 신고는 리뷰 외래 키 cascade 로 같이 지워진다 (review_reports 의 user_id 를 비울 수 있게 바꾼 뒤에도 그대로인지 본다)
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        ReviewReport::query()->create(['review_id' => $review->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/reviews', ['ids' => [$review->id]])->assertStatus(200);

        $this->assertEquals([null], ReviewReport::query()->pluck('review_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처리를_마친_신고가_있는_리뷰는_다시_신고할_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $url = "/api/trainer/reviews/{$review->id}/reports";

        $this->actingAs($this->kimMinsu)->json('post', $url)->assertStatus(200);
        ReviewReport::query()->update(['handled_at' => now()->format('Y-m-d H:i:s')]);
        $this->actingAs($this->kimMinsu)->json('post', $url)->assertStatus(200);
        $this->actingAs($this->kimMinsu)->json('post', $url)->assertStatus(403)->assertJsonPath('message', ReviewReport::ALREADY_REPORTED_MESSAGE);

        $this->assertEquals(2, ReviewReport::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_리뷰_요약을_조회할_수_있다()
    {
        $this->createReviews($this->kimMinsu, $this->leeJihoon, 10, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00', 'is_private' => 1]);
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);
        $this->createReview($this->kimMinsu, $this->parkJiyoung, ['is_private' => 1]);
        $this->createReview($this->leeJiwon, $this->leeJihoon);

        $summary = $this->getSummary();

        $this->assertEquals([13, 1, 12, 2, 92], [$summary['total'], $summary['waiting_count'], $summary['replied_count'], $summary['private_count'], $summary['reply_rate']]);
        $this->assertArrayNotHasKey('tag_counts', $summary);

        // 받은 후기가 없으면 답글률 0
        $newTrainer = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->assertEquals([0, 0], [$this->getSummary($newTrainer)['total'], $this->getSummary($newTrainer)['reply_rate']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_리뷰에_답글을_달_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon);
        $before = $this->getSummary();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/reply", ['reply' => '지훈님 꾸준함 덕분이에요! 다음엔 90kg 가봅시다 💪'])
            ->assertStatus(200)
            ->assertJsonPath('data.reply', '지훈님 꾸준함 덕분이에요! 다음엔 90kg 가봅시다 💪')
            ->assertJsonPath('data.replied_at', '2026-05-13 10:00:00')
            ->assertJsonPath('data.author_name', '이지훈');

        $after = $this->getSummary();
        $this->assertEquals([$before['waiting_count'] - 1, $before['replied_count'] + 1], [$after['waiting_count'], $after['replied_count']]);

        // 500자까지다
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/reply", ['reply' => str_repeat('가', 501)])->assertStatus(422)->assertJsonValidationErrors('reply');
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/reply", ['reply' => ''])->assertStatus(422)->assertJsonValidationErrors('reply');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_답글을_고칠_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);

        $this->travelTo(Carbon::parse('2026-05-13 11:30:00'));
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/reply", ['reply' => '다음 수업도 기대할게요!'])->assertStatus(200);

        $review->refresh();
        $this->assertEquals(['다음 수업도 기대할게요!', '2026-05-13 11:30:00'], [$review->reply, $review->replied_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_리뷰에_답글을_달_수_없다()
    {
        $review = $this->createReview($this->leeJiwon, $this->leeJihoon);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/reply", ['reply' => '감사합니다!'])
            ->assertStatus(403)
            ->assertJsonPath('message', '내가 받은 리뷰만 관리할 수 있습니다.');

        $this->assertNull($review->fresh()->reply);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_답글을_지울_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/reviews/{$review->id}/reply")
            ->assertStatus(200)
            ->assertJsonPath('data.reply', null)
            ->assertJsonPath('data.replied_at', null);

        // 답글 대기 탭에 다시 나온다
        $this->assertEquals([$review->id], collect($this->getTrainerReviews(['tab' => 'waiting'])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_답글이_없는_리뷰의_답글을_지울_수_없다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon);

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/reviews/{$review->id}/reply")
            ->assertStatus(403)
            ->assertJsonPath('message', '지울 답글이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_리뷰의_답글을_지울_수_없다()
    {
        $review = $this->createReview($this->leeJiwon, $this->leeJihoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00']);

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/reviews/{$review->id}/reply")
            ->assertStatus(403)
            ->assertJsonPath('message', '내가 받은 리뷰만 관리할 수 있습니다.');

        $this->assertEquals('감사합니다!', $review->fresh()->reply);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_리뷰를_나만_보기로_바꿀_수_있다()
    {
        $this->createReview($this->kimMinsu, $this->leeDoyoon);
        $review = $this->createReview($this->kimMinsu, $this->parkJiyoung);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 1])
            ->assertStatus(200)
            ->assertJsonPath('data.is_private', 1);

        // 회원 리뷰 목록에서 빠진다
        $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('meta.total', 1);

        // 0 으로 바꾸면 다시 들어간다
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 0])->assertStatus(200)->assertJsonPath('data.is_private', 0);
        $this->getUserReviews($this->kimMinsu)->assertStatus(200)->assertJsonPath('meta.total', 2);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", [])->assertStatus(422)->assertJsonValidationErrors('is_private');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_비공개한_후기는_트레이너가_다시_공개할_수_없다()
    {
        $review = $this->createReview($this->kimMinsu, $this->parkJiyoung);
        $toggle = fn (int $isPrivate) => $this->actingAs($this->admin, 'admin')->json('patch', '/api/admin/update', ['model_url' => "/api/admin/reviews/{$review->id}", 'is_private' => $isPrivate])->assertStatus(200);
        $publish = fn () => $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 0]);

        $toggle(1);
        $publish()->assertStatus(403)->assertJsonPath('message', '관리자가 비공개한 후기는 다시 공개할 수 없습니다.');
        $this->assertEquals(1, $review->fresh()->is_private);

        $toggle(0);
        $publish()->assertStatus(200);

        // 트레이너가 스스로 숨긴 후기는 다시 공개할 수 있다
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 1])->assertStatus(200);
        $publish()->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너_리뷰를_나만_보기로_바꿀_수_없다()
    {
        $review = $this->createReview($this->leeJiwon, $this->leeJihoon);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/reviews/{$review->id}/private", ['is_private' => 1])
            ->assertStatus(403)
            ->assertJsonPath('message', '내가 받은 리뷰만 관리할 수 있습니다.');

        $this->assertEquals(0, $review->fresh()->is_private);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_작성자_이름을_조회할_수_있다()
    {
        $this->createReview($this->kimMinsu, $this->leeJihoon);

        $this->getTrainerReviews()->assertStatus(200)->assertJsonPath('data.0.author_name', '이지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_답글을_조회할_수_있다()
    {
        $this->createReview($this->kimMinsu, $this->leeJihoon, ['reply' => '감사합니다!', 'replied_at' => '2026-05-12 10:00:00', 'created_at' => '2026-05-11 12:00:00']);
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-10 12:00:00']);

        $this->getTrainerReviews()->assertStatus(200)
            ->assertJsonPath('data.0.reply', '감사합니다!')
            ->assertJsonPath('data.0.replied_at', '2026-05-12 10:00:00')
            ->assertJsonPath('data.1.reply', null)
            ->assertJsonPath('data.1.replied_at', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_나만_보기를_조회할_수_있다()
    {
        $this->createReview($this->kimMinsu, $this->leeJihoon, ['is_private' => 1, 'created_at' => '2026-05-11 12:00:00']);
        $this->createReview($this->kimMinsu, $this->leeDoyoon, ['created_at' => '2026-05-10 12:00:00']);

        $this->getTrainerReviews()->assertStatus(200)->assertJsonPath('data.0.is_private', 1)->assertJsonPath('data.1.is_private', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_리뷰_목록을_조회할_수_있다()
    {
        $gangnamReview = $this->createReview($this->kimMinsu, $this->leeJihoon, ['content' => '스쿼트 자세를 교정해주셨어요.', 'created_at' => '2026-05-10 23:30:00']);
        $privateReview = $this->createReview($this->leeJiwon, $this->leeDoyoon, ['is_private' => 1, 'created_at' => '2026-05-01 12:00:00']);
        $seolleungReview = $this->createReview($this->kimMinsu, $this->createCenterUser($this->seolleung->id, '정태우'), ['created_at' => '2026-04-20 12:00:00']);

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $data) => collect($this->json('get', '/api/admin/reviews', $data)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$gangnamReview->id, $privateReview->id, $seolleungReview->id], $idsOf([]));
        $this->assertEquals([$seolleungReview->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$privateReview->id], $idsOf(['trainer_id' => $this->leeJiwon->id]));
        $this->assertEquals([$privateReview->id], $idsOf(['is_private' => 1]));
        $this->assertEquals([$gangnamReview->id], $idsOf(['word' => '스쿼트']));
        // 끝 날짜는 그날 23:59:59 까지다
        $this->assertEquals([$gangnamReview->id, $privateReview->id], $idsOf(['started_at' => '2026-05-01', 'ended_at' => '2026-05-10']));
        $this->assertEquals([$seolleungReview->id, $privateReview->id, $gangnamReview->id], $idsOf(['order_by' => 'created_at', 'order_direction' => 'asc']));

        // 관리자에게는 이름 그대로와 트레이너가 나간다
        $row = $this->json('get', '/api/admin/reviews')->json('data.0');
        $this->assertEquals(['이*훈', '김민수'], [$row['author_name'], $row['trainer']['name']]);

        $this->json('get', '/api/admin/reviews', ['order_by' => 'content'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/reviews', ['order_by' => 'rating'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_리뷰를_조회할_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeDoyoon, ['content' => '무릎 통증이 많이 좋아졌어요.']);

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/reviews/{$review->id}")->assertStatus(200)
            ->assertJsonPath('data.content', '무릎 통증이 많이 좋아졌어요.')
            ->assertJsonPath('data.author_name', '이*윤')
            ->assertJsonPath('data.trainer.name', '김민수')
            ->assertJsonPath('data.round', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_리뷰를_수정할_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/reviews/{$review->id}", [
            'content' => '관리자가 고친 글',
            'reply' => '관리자가 단 답글',
            'is_private' => 1,
        ])->assertStatus(200)->assertJsonPath('data.content', '관리자가 고친 글');

        $review->refresh();
        $this->assertEquals(['관리자가 고친 글', '관리자가 단 답글', '2026-05-13 10:00:00', 1, $this->leeJihoon->id], [
            $review->content, $review->reply, $review->replied_at, $review->is_private, $review->center_user_id,
        ]);

        // 답글을 비우면 답글 대기로 돌아간다
        $this->json('patch', "/api/admin/reviews/{$review->id}", ['content' => '관리자가 고친 글', 'reply' => null, 'is_private' => 0])->assertStatus(200);
        $this->assertEquals([null, null, 0], [$review->fresh()->reply, $review->fresh()->replied_at, $review->fresh()->is_private]);

        $this->json('patch', "/api/admin/reviews/{$review->id}", ['content' => '', 'is_private' => 0])->assertStatus(422)->assertJsonValidationErrors('content');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_리뷰를_삭제할_수_있다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon);
        $other = $this->createReview($this->kimMinsu, $this->leeDoyoon);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/reviews', ['ids' => [$review->id]])->assertStatus(200);

        $this->assertFalse(Review::query()->whereKey($review->id)->exists());
        $this->assertNotNull($review->lesson->fresh());
        $this->assertEquals([$other->id], collect($this->getTrainerReviews()->json('data'))->pluck('id')->all());
        $this->assertEquals(1, $this->getSummary()['total']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_리뷰_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/admin/reviews')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->user)->json('get', '/api/admin/reviews')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_리뷰의_작성자를_바꿀_수_없다()
    {
        $review = $this->createReview($this->kimMinsu, $this->leeJihoon, ['created_at' => '2026-05-10 12:00:00']);
        $this->actingAs($this->admin, 'admin');

        $fieldsList = [
            ['center_user_id' => $this->leeDoyoon->id], ['trainer_id' => $this->leeJiwon->id], ['reply' => '공용 수정 답글'],
            ['lesson_id' => Lesson::factory()->completed()->create()->id], ['created_at' => '2020-01-01 00:00:00'], ['is_private' => 1, 'content' => '공용 수정 글'],
        ];
        foreach ($fieldsList as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/reviews/{$review->id}", ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '리뷰는 리뷰 수정에서 바꿔 주세요.');
        }

        $review->refresh();
        $this->assertEquals([$this->leeJihoon->id, $this->kimMinsu->id, null, '2026-05-10 12:00:00', 0], [
            $review->center_user_id, $review->trainer_id, $review->reply, $review->created_at->format('Y-m-d H:i:s'), $review->is_private,
        ]);

        // 목록의 나만 보기 토글은 받는다
        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/reviews/{$review->id}", 'is_private' => 1])->assertStatus(200);
        $this->assertEquals(1, $review->fresh()->is_private);
    }
}
