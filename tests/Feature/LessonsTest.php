<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;
use App\Models\Message;
use App\Models\Notification;
use App\Models\PtBooking;
use App\Models\PushToken;
use App\Models\Routine;
use App\Models\Trainer;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

/*
 * 08 수업과 수업일지의 수업(Lesson): 회원 마이피티(다가오는 일정, 지난 수업)와 수업일지확인, 트레이너 전체 일정과 회원별 PT 내역,
 * 수업 상세, 수업 시작, 메모, 종료와 12 PT 수업 종료 카드, 관리자 수업 API, 수업 Resource.
 * 수업일지, 운동 행, 세트 기록, 임시저장과 관리자 수업일지 API 는 LessonJournalsTest 가 본다
 */
class LessonsTest extends BaseTestCase
{
    use CreatesLessons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
    }

    private function getUserLessons(array $query = [])
    {
        return $this->actingAs($this->user)->json('get', '/api/lessons', $query);
    }

    private function getTrainerLessons(array $query = [], ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', '/api/trainer/lessons', $query);
    }

    private function idsOf($response): array
    {
        return collect($response->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 끝난 수업. 기본은 오늘 08:00 에 시작해 08:58 에 끝났다
    private function createCompletedLesson(array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        $scheduledStartedAt = Carbon::parse($attributes['scheduled_started_at'] ?? '2026-05-12 08:00:00');

        return $this->createLesson([
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'ended_at' => $scheduledStartedAt->copy()->addMinutes(58)->format('Y-m-d H:i:s'),
            'status' => LessonStatus::COMPLETED,
            ...$attributes,
        ], $centerUser, $trainer);
    }

    /*
     * 작성한 수업일지. 바벨 백 스쿼트는 60kg 12회, 70kg 10회, 80kg 8회, 80kg 6회를 기록하고 코멘트가 있다. 레그 프레스 45°는 기록이 없다.
     * 작성일은 수업 30분 뒤다
     */
    private function createWrittenJournal(Lesson $lesson): LessonJournal
    {
        $journal = LessonJournal::factory()->written()->create([
            'lesson_id' => $lesson->id,
            'routine_id' => $this->routine->id,
            'review' => '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.',
            'written_at' => Carbon::parse($lesson->ended_at)->addMinutes(30)->format('Y-m-d H:i:s'),
        ]);
        $squat = LessonJournalExercise::factory()->create([
            'lesson_journal_id' => $journal->id,
            'exercise_id' => $this->exercises['squat']->id,
            'order' => 1,
            'comment' => '척추 중립 유지가 아직 어려워요.',
        ]);
        LessonJournalExercise::factory()->create(['lesson_journal_id' => $journal->id, 'exercise_id' => $this->exercises['legPress']->id, 'order' => 2]);

        foreach ([[60, 12], [70, 10], [80, 8], [80, 6]] as $index => [$weight, $reps]) {
            LessonJournalSet::factory()->create([
                'lesson_journal_exercise_id' => $squat->id,
                'weight' => $weight,
                'reps' => $reps,
                'created_at' => Carbon::parse($lesson->started_at)->addMinutes(($index + 1) * 3),
            ]);
        }

        return $journal;
    }

    private function createUserTrainerConversation(CenterUser $centerUser, Trainer $trainer): Conversation
    {
        return Conversation::factory()->create([
            'center_id' => $this->gangnam->id,
            'type' => ConversationType::USER_TRAINER,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다가오는_수업을_가까운_순으로_조회할_수_있다()
    {
        // 오늘 0시 이후의 예정, 진행 중 수업이 가까운 것부터 나온다. 오늘 아침에 시작하지 않고 지난 수업도 예정이라 나온다
        $tomorrow = $this->createLesson(['scheduled_started_at' => '2026-05-13 19:00:00', 'round' => 12]);
        $inProgress = $this->createStartedLesson();
        $morning = $this->createLesson(['scheduled_started_at' => '2026-05-12 07:00:00', 'round' => 10]);
        // 어제 예정으로 남은 수업, 끝난 수업은 나오지 않는다
        $this->createLesson(['scheduled_started_at' => '2026-05-11 19:00:00']);
        $this->createCompletedLesson();

        $this->assertEquals([$morning->id, $inProgress->id, $tomorrow->id], $this->idsOf($this->getUserLessons(['status' => LessonStatus::SCHEDULED])));

        // 마이피티 다가오는 일정은 첫 수업만 받는다. 장소, 트레이너, 진행 중 수업의 부위와 운동 칩을 같이 싣는다
        $this->getUserLessons(['status' => LessonStatus::SCHEDULED, 'per_page' => 1])
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.id', $morning->id)
            ->assertJsonPath('data.0.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.0.trainer.name', '김민수')
            ->assertJsonPath('data.0.journal', null);

        $inProgressRow = collect($this->getUserLessons(['status' => LessonStatus::SCHEDULED])->json('data'))->firstWhere('id', $inProgress->id);
        $this->assertEquals([LessonStatus::IN_PROGRESS, 'LOWER'], [$inProgressRow['status'], $inProgressRow['journal']['body_part']]);
        $this->assertEquals(['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션', '카프 레이즈'], collect($inProgressRow['journal']['exercises'])->pluck('exercise.name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지난_수업을_최근_순으로_조회할_수_있다()
    {
        $fifth = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-05 19:00:00', 'round' => 8]);
        $ninth = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-09 19:00:00', 'round' => 10]);
        $seventh = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-07 19:00:00', 'round' => 9]);
        $upcoming = $this->createLesson();

        $this->assertEquals([$ninth->id, $seventh->id, $fifth->id], $this->idsOf($this->getUserLessons(['status' => LessonStatus::COMPLETED])));

        // 상태를 주지 않으면 취소하지 않은 모든 수업이 최근 수업부터 나온다
        $this->assertEquals([$upcoming->id, $ninth->id, $seventh->id, $fifth->id], $this->idsOf($this->getUserLessons()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_수업_목록에_취소된_수업과_다른_회원의_수업은_나오지_않는다()
    {
        $mine = $this->createLesson();
        $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => '2026-05-13 19:00:00']);
        $this->createLesson([], $this->parkJiyoung);
        // 같은 회원 계정의 다른 센터 명부 행 수업
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createLesson([], $seolleungLeeJihoon);

        foreach ([[], ['status' => LessonStatus::SCHEDULED]] as $query) {
            $this->assertEquals([$mine->id], $this->idsOf($this->getUserLessons($query)));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_수업_목록을_조회할_수_없다()
    {
        $this->createLesson();

        // 지금 센터를 고르지 않았거나, 지금 센터에 이어진 명부 행이 없다
        foreach ([null, $this->seolleung->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->getUserLessons()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업일지를_조회할_수_있다()
    {
        $lesson = $this->createCompletedLesson();
        $this->createWrittenJournal($lesson);

        $data = $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        // 트레이너 카드, 날짜 줄(예정 시각, 운동 58분), 오늘 총평, 작성자 줄(트레이너 이름, 작성일)
        $this->assertEquals(['김민수', '2026-05-12 08:00:00', 58], [$data['trainer']['name'], $data['scheduled_started_at'], $data['duration_minutes']]);
        $this->assertEquals(['오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.', '2026-05-12 09:28:00'], [$data['journal']['review'], $data['journal']['written_at']]);

        // 운동 카드: 이름, 대표 세트, 코멘트. 기록이 없는 운동은 대표 세트가 없다
        $this->assertEquals(
            [['바벨 백 스쿼트', ['weight' => 80, 'reps' => 8], '척추 중립 유지가 아직 어려워요.'], ['레그 프레스 45°', null, null]],
            collect($data['journal']['exercises'])->map(fn (array $exercise) => [$exercise['exercise']['name'], $exercise['best_set'], $exercise['comment']])->all()
        );
        $this->assertCount(4, $data['journal']['exercises'][0]['sets']);
        // 회원 경로라 트레이너 연락처는 내려가지 않는다
        $this->assertArrayNotHasKey('contact', $data['trainer']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_수업일지를_조회할_수_없다()
    {
        $parkJiyoungLesson = $this->createCompletedLesson([], $this->parkJiyoung);
        $this->createWrittenJournal($parkJiyoungLesson);

        $this->actingAs($this->user)->json('get', "/api/lessons/{$parkJiyoungLesson->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 수업이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_바꾼_뒤에도_예전_센터_수업일지를_조회할_수_있다()
    {
        // 지금 센터가 아닌 예전 센터 명부 행의 수업. 예전 센터 대화에 남은 수업일지 도착 카드의 [수업일지 열기]가 연다 (만족도 응답과 같은 기준)
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungLesson = $this->createCompletedLesson([], $seolleungLeeJihoon);
        $this->createWrittenJournal($seolleungLesson);

        $this->actingAs($this->user)->json('get', "/api/lessons/{$seolleungLesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $seolleungLesson->id)
            ->assertJsonPath('data.trainer.name', $seolleungLesson->trainer->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_작성되지_않은_수업일지를_조회할_수_없다()
    {
        // 시작하지 않은 수업, 시작했지만 작성완료하지 않은 수업
        $notStarted = $this->createLesson();
        $notWritten = $this->createCompletedLesson();
        LessonJournal::factory()->create(['lesson_id' => $notWritten->id]);

        foreach ([$notStarted, $notWritten] as $lesson) {
            $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '아직 수업일지가 작성되지 않았어요.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_수업의_수업일지를_조회할_수_있다()
    {
        $lesson = $this->createCompletedLesson();
        $this->createWrittenJournal($lesson);

        $data = $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        // 이름 줄(회원 이름, 회차), 트레이너 카드(트레이너 이름, 예정 시각, 운동 58분), 오늘 총평과 작성일
        $this->assertEquals(['이지훈', 11, '김민수', '2026-05-12 08:00:00', 58], [$data['center_user']['name'], $data['round'], $data['trainer']['name'], $data['scheduled_started_at'], $data['duration_minutes']]);
        $this->assertEquals(['오늘 전체적으로 스쿼트 폼이 많이 안정됐어요.', '2026-05-12 09:28:00'], [$data['journal']['review'], $data['journal']['written_at']]);
        $this->assertEquals(
            [['바벨 백 스쿼트', ['weight' => 80, 'reps' => 8], '척추 중립 유지가 아직 어려워요.'], ['레그 프레스 45°', null, null]],
            collect($data['journal']['exercises'])->map(fn (array $exercise) => [$exercise['exercise']['name'], $exercise['best_set'], $exercise['comment']])->all()
        );
        // 트레이너 수업 메모와 회원 만족도 응답은 대표 경로에 내려가지 않는다
        $this->assertArrayNotHasKey('memo', $data);
        $this->assertArrayNotHasKey('satisfaction', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_보내지_않은_수업일지의_내용을_받지_않는다()
    {
        // 시작하지 않은 수업은 일지가 없고, 지난 수업 기록에서 저장만 한 일지는 총평과 코멘트가 비어서 온다 (회원에게 보내기 전)
        $notStarted = $this->createLesson();
        $unsent = $this->createCompletedLesson();
        $journal = $this->createWrittenJournal($unsent);
        $journal->update(['written_at' => null]);

        $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/lessons/{$notStarted->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.journal', null);

        $data = $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/lessons/{$unsent->id}")->assertStatus(200)->json('data');
        $this->assertEquals([null, null, null], [$data['journal']['written_at'], $data['journal']['review'], $data['journal']['exercises'][0]['comment']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_수업의_수업일지를_조회할_수_없다()
    {
        // 김민수가 짐무드 선릉점에서 한 수업. 강남점 대표의 지금 센터가 아니다
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungLesson = $this->createCompletedLesson([], $seolleungCenterUser);
        $this->createWrittenJournal($seolleungLesson);

        $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/lessons/{$seolleungLesson->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 센터 수업만 볼 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_수업_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 API 의 api 가드에서 통하지 않아 401 이다 (UserMiddleware)
        $lesson = $this->createLesson();

        $this->actingAs($this->kimMinsu)->json('get', '/api/lessons')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->kimMinsu)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_고른_날짜의_수업을_시간순으로_조회할_수_있다()
    {
        $evening = $this->createLesson();
        $morning = $this->createCompletedLesson();
        $afternoon = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00', 'round' => 1], $this->parkJiyoung);
        $tomorrow = $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00']);

        $response = $this->getTrainerLessons(['date' => '2026-05-12']);
        $this->assertEquals([$morning->id, $afternoon->id, $evening->id], $this->idsOf($response));
        // 일정 행 이름은 명부 행 이름이다. 시작하지 않은 수업은 일지가 없다
        $this->assertEquals(['이지훈', '박지영', '이지훈'], collect($response->json('data'))->pluck('center_user.name')->all());
        $this->assertNull($response->json('data.0.journal'));

        // 날짜를 주지 않으면 최근 수업부터다
        $this->assertEquals([$tomorrow->id, $evening->id, $afternoon->id, $morning->id], $this->idsOf($this->getTrainerLessons()));

        $this->getTrainerLessons(['date' => '2026/05/12'])->assertStatus(422)->assertJsonValidationErrors('date');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_날짜별_수업_건수를_같이_받는다()
    {
        // 완료 2, 진행 중 1, 예정 1, 취소 1 (취소는 세지 않는다). 다른 날 수업은 세지 않는다
        $this->createCompletedLesson();
        $this->createCompletedLesson(['scheduled_started_at' => '2026-05-12 10:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00'], $this->parkJiyoung);
        $this->createStartedLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 16:00:00', 'status' => LessonStatus::CANCELED]);
        $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00']);

        $counts = ['total' => 4, 'completed' => 2, 'scheduled' => 2];
        $this->getTrainerLessons(['date' => '2026-05-12'])->assertStatus(200)->assertJsonPath('counts', $counts)->assertJsonCount(4, 'data');

        // 상태 칩과 상관없이 그날 수로 센다
        $this->getTrainerLessons(['date' => '2026-05-12', 'status' => LessonStatus::COMPLETED])->assertStatus(200)->assertJsonPath('counts', $counts)->assertJsonCount(2, 'data');

        // 날짜를 주지 않으면 건수를 넣지 않는다
        $this->getTrainerLessons()->assertStatus(200)->assertJsonMissingPath('counts');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예정_칩으로_예정과_진행_중_수업만_조회할_수_있다()
    {
        $inProgress = $this->createStartedLesson();
        $scheduled = $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung);
        $this->createCompletedLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 16:00:00', 'status' => LessonStatus::CANCELED]);

        $response = $this->getTrainerLessons(['date' => '2026-05-12', 'status' => LessonStatus::SCHEDULED]);

        $this->assertEquals([$inProgress->id, $scheduled->id], $this->idsOf($response));
        $this->assertEquals([LessonStatus::IN_PROGRESS, LessonStatus::SCHEDULED], collect($response->json('data'))->pluck('status')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_완료_칩으로_완료한_수업만_조회할_수_있다()
    {
        $completed = $this->createCompletedLesson();
        $this->createStartedLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung);

        $this->assertEquals([$completed->id], $this->idsOf($this->getTrainerLessons(['date' => '2026-05-12', 'status' => LessonStatus::COMPLETED])));
        $this->getTrainerLessons(['status' => 'IN_PROGRESS'])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원별_수업을_조회할_수_있다()
    {
        // 11 회원 상세 PT 내역: 그 명부 행의 수업만 최근 수업부터다
        $ninth = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-09 19:00:00', 'round' => 10]);
        $twelfth = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-12 08:00:00']);
        $this->createCompletedLesson(['scheduled_started_at' => '2026-05-10 19:00:00'], $this->parkJiyoung);

        $this->assertEquals([$twelfth->id, $ninth->id], $this->idsOf($this->getTrainerLessons(['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_수업을_조회할_수_없다()
    {
        // 회원별 수업은 지금 센터에서 TrainerUser 로 이어진 담당 회원만 본다 (00 공통 규칙 담당 회원 확인)
        $kimMinji = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '김민지']);
        $this->createLesson([], $kimMinji);

        $this->getTrainerLessons(['center_user_id' => $kimMinji->id])->assertStatus(403)->assertJsonPath('message', '담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_수업_목록에는_내_수업과_지금_센터_수업만_나온다()
    {
        $mine = $this->createLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 10:00:00'], null, $this->parkJungho);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 12:00:00'], $seolleungCenterUser);

        foreach ([[], ['date' => '2026-05-12']] as $query) {
            $this->assertEquals([$mine->id], $this->idsOf($this->getTrainerLessons($query)));
        }
        $this->getTrainerLessons(['date' => '2026-05-12'])->assertJsonPath('counts.total', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_수업_목록을_조회할_수_없다()
    {
        $this->createLesson();

        // 지금 센터를 비웠거나, 지금 센터에서 퇴사 처리됐다
        $this->kimMinsu->update(['center_id' => null]);
        $this->getTrainerLessons()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->kimMinsu->update(['center_id' => $this->gangnam->id]);
        CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->getTrainerLessons()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업_상세를_조회할_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();

        $data = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        // 진행 중 띠 "이지훈", 회차. 트레이너에게는 회원 이름만 내려간다
        $this->assertEquals(['이지훈', 11, '여름맞이 특가 PT 30회권'], [$data['center_user']['name'], $data['round'], $data['pt_ticket']['name']]);
        $this->assertArrayNotHasKey('contact', $data['center_user']);

        // 수업 루틴: 운동 번호 순서, 운동 이름, 세트 진행 카드의 목표값
        $routine = $data['journal']['routine'];
        $this->assertEquals('하체 집중 루틴', $routine['title']);
        $this->assertEquals(['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션', '카프 레이즈'], collect($routine['routine_exercises'])->pluck('exercise.name')->all());
        $this->assertEquals([[60, 12], [70, 10], [80, 8], [80, 6]], collect($routine['routine_exercises'][0]['routine_sets'])->map(fn (array $set) => [$set['weight'], $set['reps']])->all());

        // 일지 운동 행, 기록한 세트(아직 없다), 지금 세트(첫 운동의 첫 세트), 임시저장 수
        $this->assertCount(6, $data['journal']['exercises']);
        $this->assertEquals([[], null], [$data['journal']['exercises'][0]['sets'], $data['journal']['exercises'][0]['best_set']]);
        $this->assertEquals([$routineSetIds->first(), 0], [$data['journal']['current_routine_set_id'], $data['journal']['drafts_count']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업을_조회할_수_없다()
    {
        $lesson = $this->createLesson();

        $this->actingAs($this->parkJungho)->json('get', "/api/trainer/lessons/{$lesson->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 수업이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_아닌_수업을_조회할_수_없다()
    {
        // 지금 센터를 선릉점으로 바꾼 뒤 예전 센터(강남점) 수업 주소로 들어왔다
        $lesson = $this->createLesson();
        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 수업이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_루틴으로_수업을_시작할_수_있다()
    {
        // 예정 시각 10분 전에 시작한다 (수업시작확정 모달 "10분 전")
        $lesson = $this->createLesson();

        $response = $this->startLesson($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $lesson->id)
            ->assertJsonPath('data.status', LessonStatus::IN_PROGRESS)
            ->assertJsonPath('data.started_at', '2026-05-12 18:50:00')
            ->assertJsonPath('data.journal.routine_id', $this->routine->id)
            ->assertJsonPath('data.journal.body_part', 'LOWER')
            ->assertJsonPath('data.journal.written_at', null)
            ->assertJsonPath('data.journal.routine.title', '하체 집중 루틴');

        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:50:00', 'ended_at' => null]);

        // 일지 하나와 루틴 운동 6개가 같은 순서로 옮겨진다
        $journal = LessonJournal::query()->where('lesson_id', $lesson->id)->sole();
        $this->assertEquals([$this->routine->id, 'LOWER', null, null], [$journal->routine_id, $journal->body_part, $journal->review, $journal->written_at]);
        $this->assertEquals(range(1, 6), $journal->exercises()->ordered()->pluck('order')->all());
        $this->assertEquals($journal->exercises()->ordered()->pluck('id')->all(), collect($response->json('data.journal.exercises'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업을_시작할_때_트레이너_루틴_수업_순서로_잡는다()
    {
        // 잠그는 순서는 트레이너, 루틴, 수업이다 (루틴 수정이 루틴 행을 잡은 뒤 진행 중 수업을 잡는다). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lesson = $this->createLesson();
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->routine, $lesson], [LessonJournal::class]);

        $this->startLesson($lesson)->assertStatus(200);

        $this->assertEquals(['Trainer', 'Routine', 'Lesson', 'new LessonJournal'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업을_시작할_수_없다()
    {
        $parkJunghoLesson = $this->createLesson([], null, $this->parkJungho);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson([], $seolleungCenterUser);
        $seolleungRoutine = $this->createFocusedRoutine($seolleungCenterUser);

        foreach ([[$parkJunghoLesson, $this->routine], [$seolleungLesson, $seolleungRoutine]] as [$lesson, $routine]) {
            $this->startLesson($lesson, $routine)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');
        }

        $this->assertEquals(0, LessonJournal::query()->count());
        $this->assertEquals(0, Lesson::query()->where('status', LessonStatus::IN_PROGRESS)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예정_상태가_아닌_수업을_시작할_수_없다()
    {
        $inProgress = $this->createStartedLesson();

        // 진행 중 수업은 진행 중 수업 확인보다 상태 확인이 먼저다
        foreach ([$inProgress, $this->createCompletedLesson(), $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => '2026-05-12 21:00:00'])] as $lesson) {
            $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', '예정된 수업만 시작할 수 있습니다.');
        }

        $this->assertEquals(1, LessonJournal::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_오늘이_아닌_수업을_시작할_수_없다()
    {
        // 내일 수업은 오늘 수업이 아니라서, 어제 예정으로 남은 수업은 예약 시간이 지나서 시작할 수 없다 (지난 수업 기록으로 남긴다)
        foreach (['2026-05-13 08:00:00' => '오늘 수업만 시작할 수 있습니다.', '2026-05-11 23:00:00' => Lesson::START_MISSED_MESSAGE] as $scheduledStartedAt => $message) {
            $lesson = $this->createLesson(['scheduled_started_at' => $scheduledStartedAt]);

            $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', $message);
            $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
        }

        $this->assertEquals(0, LessonJournal::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_회원이나_다른_트레이너의_루틴으로_수업을_시작할_수_없다()
    {
        $lesson = $this->createLesson();
        $parkJiyoungRoutine = $this->createFocusedRoutine($this->parkJiyoung);
        $parkJunghoRoutine = $this->createFocusedRoutine($this->leeJihoon, [], $this->parkJungho);
        // 관리자가 지운 루틴
        $deletedRoutine = $this->createFocusedRoutine($this->leeJihoon);
        $deletedRoutine->delete();

        foreach ([$parkJiyoungRoutine->id, $parkJunghoRoutine->id, $deletedRoutine->id, 0] as $routineId) {
            $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/start", ['routine_id' => $routineId])
                ->assertStatus(403)
                ->assertJsonPath('message', '이 회원의 루틴이 아닙니다.');
        }

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/start")->assertStatus(422)->assertJsonValidationErrors('routine_id');
        $this->assertEquals([LessonStatus::SCHEDULED, 0], [$lesson->fresh()->status, LessonJournal::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_임시저장한_루틴으로_수업을_시작할_수_없다()
    {
        $lesson = $this->createLesson();
        $draft = $this->createFocusedRoutine($this->leeJihoon, $this->draftAttributes());

        $this->startLesson($lesson, $draft)->assertStatus(403)->assertJsonPath('message', '저장한 루틴으로만 시작할 수 있습니다.');
        $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_운동이_없는_루틴으로_수업을_시작할_수_없다()
    {
        $lesson = $this->createLesson();
        $emptyRoutine = Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'title' => '상체 집중 루틴']);

        $this->startLesson($lesson, $emptyRoutine)->assertStatus(403)->assertJsonPath('message', '운동이 없는 루틴으로는 시작할 수 없습니다.');
        $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_중인_수업이_있으면_다른_수업을_시작할_수_없다()
    {
        // 다른 센터(선릉점)에서 진행 중인 수업도 센다. 그 수업은 지금 센터 홈에 나오지 않아 어느 센터 수업인지 알린다
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:00:00', 'status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:00:00'], $seolleungCenterUser);
        $lesson = $this->createLesson();

        $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', "{$this->seolleung->name}에서 진행 중인 수업을 먼저 종료해주세요.");
        $this->assertEquals([LessonStatus::SCHEDULED, 0], [$lesson->fresh()->status, LessonJournal::query()->count()]);

        // 같은 센터에서 진행 중인 수업이면 센터 이름 없이 알린다 (지금 센터 홈 다음 수업 카드가 그 수업이다)
        $seolleungLesson->update(['status' => LessonStatus::COMPLETED, 'ended_at' => '2026-05-12 18:40:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:10:00', 'status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:10:00'], $this->parkJiyoung);

        $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', Lesson::IN_PROGRESS_EXISTS_MESSAGE);
        $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_같은_수업을_두_번_시작할_수_없다()
    {
        $lesson = $this->createLesson();

        $this->startLesson($lesson)->assertStatus(200);
        $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', '예정된 수업만 시작할 수 있습니다.');

        $this->assertEquals(1, LessonJournal::query()->where('lesson_id', $lesson->id)->count());

        /*
         * 동시에 들어오는 두 요청은 트레이너 행과 수업 행 lockForUpdate 로 줄을 세우고 lesson_journals.lesson_id unique 가 마지막으로 막는다.
         * 테스트 DB 가 SQLite 라 동시 요청은 재현되지 않아 여기서는 DB 제약만 본다. MySQL 에서 같은 수업 시작 두 요청, 같은 트레이너의 다른 두 수업 시작 요청을 동시에 보내 하나만 되는지 확인한다
         */
        $this->expectException(QueryException::class);
        LessonJournal::query()->create(['lesson_id' => $lesson->id, 'routine_id' => $this->routine->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_시작이_잠금을_기다리는_사이_다른_요청이_수업을_시작하면_시작되지_않는다()
    {
        // 잠금을 기다리는 사이 먼저 온 시작 요청이 끝났다. 잠근 뒤 다시 읽은 수업 상태로 확인한다 (동시 요청 자체는 SQLite 로 재현하지 않는다)
        $lesson = $this->createLesson();
        $this->changeWhenLocked($this->kimMinsu, fn () => Lesson::query()->whereKey($lesson->id)->update(['status' => LessonStatus::IN_PROGRESS, 'started_at' => now()->format('Y-m-d H:i:s')]));

        $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', '예정된 수업만 시작할 수 있습니다.');
        $this->assertEquals(0, LessonJournal::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_시작한_수업을_예정으로_되돌리면_수업일지를_지우고_트레이너가_다시_시작한다()
    {
        // 관리자가 진행 중 수업을 예정으로 되돌렸다. 지난 시작의 일지는 관리자 수업일지 삭제로 지운 뒤에 다시 시작한다
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();
        $this->completeSet($lesson, $routineSetIds[0])->assertStatus(200);
        $this->assertEquals(1, LessonJournalSet::query()->count());

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::SCHEDULED,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200)->assertJsonPath('data.journal', null);

        $this->assertEquals(0, LessonJournal::query()->where('lesson_id', $lesson->id)->count());
        $this->assertEquals(0, LessonJournalExercise::query()->count());
        $this->assertEquals(0, LessonJournalSet::query()->count());

        $this->startLesson($lesson)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::IN_PROGRESS);
        $this->assertEquals(1, LessonJournal::query()->where('lesson_id', $lesson->id)->count());

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::IN_PROGRESS,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200);
        $this->assertEquals(1, LessonJournal::query()->where('lesson_id', $lesson->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업일지가_남아_있는_예정_수업을_시작할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $lesson->update(['status' => LessonStatus::SCHEDULED]);

        $this->startLesson($lesson)->assertStatus(403)->assertJsonPath('message', '이미 수업일지가 있는 수업입니다.');
        $this->assertEquals(1, LessonJournal::query()->where('lesson_id', $lesson->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업_메모를_저장할_수_있다()
    {
        $lesson = $this->createStartedLesson();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/memo", ['memo' => '허리가 자꾸 뒤로 빠짐. 다음 수업 코어 보강'])
            ->assertStatus(200)
            ->assertJsonPath('data.memo', '허리가 자꾸 뒤로 빠짐. 다음 수업 코어 보강');
        $this->assertEquals('허리가 자꾸 뒤로 빠짐. 다음 수업 코어 보강', $lesson->fresh()->memo);

        // 빈 값으로 보내면 지운다
        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/memo", ['memo' => ''])->assertStatus(200)->assertJsonPath('data.memo', null);
        $this->assertNull($lesson->fresh()->memo);

        $this->json('patch', "/api/trainer/lessons/{$lesson->id}/memo", ['memo' => str_repeat('가', Lesson::MEMO_MAX_LENGTH + 1)])->assertStatus(422)->assertJsonValidationErrors('memo');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_메모의_줄바꿈은_한_글자로_세고_LF_로_저장한다()
    {
        // 앱은 글을 multipart 로 보내서 브라우저가 줄바꿈(LF)을 CRLF 로 바꾼다. 화면은 줄바꿈을 한 글자로 세어 300자까지 받는다
        // 9글자와 줄바꿈 30줄이라 끝 줄바꿈을 지우면 화면 기준 299자, CRLF 로 세면 328자다
        $lesson = $this->createStartedLesson();
        $memo = str_repeat("가나다라마바사아자\r\n", 30);

        // 앱처럼 JSON 이 아닌 폼 요청(POST 와 _method)으로 보낸다
        $this->actingAs($this->kimMinsu)
            ->withHeader('Accept', 'application/json')
            ->post("/api/trainer/lessons/{$lesson->id}/memo", ['memo' => $memo, '_method' => 'patch'])
            ->assertStatus(200);

        $savedMemo = $lesson->fresh()->memo;
        $this->assertEquals(rtrim(str_replace("\r\n", "\n", $memo)), $savedMemo);
        $this->assertEquals(299, mb_strlen($savedMemo));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업에_메모를_저장할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:00:00'], $seolleungCenterUser);

        foreach ([[$lesson, $this->parkJungho], [$seolleungLesson, $this->kimMinsu]] as [$targetLesson, $trainer]) {
            $this->actingAs($trainer)->json('patch', "/api/trainer/lessons/{$targetLesson->id}/memo", ['memo' => '메모'])
                ->assertStatus(403)
                ->assertJsonPath('message', '본인 수업이 아닙니다.');
        }

        $this->assertEquals([null, null], [$lesson->fresh()->memo, $seolleungLesson->fresh()->memo]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_중이_아닌_수업에_메모를_저장할_수_없다()
    {
        foreach ([$this->createLesson(), $this->createCompletedLesson()] as $lesson) {
            $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/memo", ['memo' => '메모'])
                ->assertStatus(403)
                ->assertJsonPath('message', '진행 중인 수업이 아닙니다.');
            $this->assertNull($lesson->fresh()->memo);
        }
    }

    private function pauseLesson(Lesson $lesson, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/pause");
    }

    private function resumeLesson(Lesson $lesson, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/resume");
    }

    private function showTrainerLesson(Lesson $lesson)
    {
        return $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}");
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업을_일시정지하고_다시_시작할_수_있다()
    {
        // 18:50 에 시작한 수업. 멈춘 동안은 수업 시간이 서 있고, 다시 시작하면 멈춘 시간을 빼고 이어 센다
        $lesson = $this->createStartedLesson();
        $this->showTrainerLesson($lesson)->assertJsonPath('data.paused_at', null)->assertJsonPath('data.elapsed_seconds', 0);

        $this->travel(10)->minutes();
        $this->pauseLesson($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::IN_PROGRESS)
            ->assertJsonPath('data.paused_at', '2026-05-12 19:00:00')
            ->assertJsonPath('data.elapsed_seconds', 600);

        $this->travel(5)->minutes();
        $this->showTrainerLesson($lesson)->assertJsonPath('data.elapsed_seconds', 600);

        $this->resumeLesson($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 600);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => null, 'paused_seconds' => 300]);

        $this->travel(1)->minutes();
        $this->showTrainerLesson($lesson)->assertJsonPath('data.elapsed_seconds', 660);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_멈춘_수업을_다시_멈추거나_멈추지_않은_수업을_다시_시작할_수_없다()
    {
        $lesson = $this->createStartedLesson();

        $this->resumeLesson($lesson)->assertStatus(403)->assertJsonPath('message', '멈추지 않은 수업입니다.');

        $this->pauseLesson($lesson)->assertStatus(200);
        $this->travel(3)->minutes();
        // 두 번 눌러도 멈춘 시각이 처음 누른 시각에 남는다
        $this->pauseLesson($lesson)->assertStatus(403)->assertJsonPath('message', '이미 멈춘 수업입니다.');

        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => '2026-05-12 18:50:00', 'paused_seconds' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_중이_아닌_수업을_멈추거나_다시_시작할_수_없다()
    {
        foreach ([$this->createLesson(), $this->createCompletedLesson()] as $lesson) {
            $this->pauseLesson($lesson)->assertStatus(403)->assertJsonPath('message', '진행 중인 수업이 아닙니다.');
            $this->resumeLesson($lesson)->assertStatus(403)->assertJsonPath('message', '진행 중인 수업이 아닙니다.');
            $this->assertNull($lesson->fresh()->paused_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업이나_다른_센터_수업을_멈출_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:00:00'], $seolleungCenterUser);

        foreach ([[$lesson, $this->parkJungho], [$seolleungLesson, $this->kimMinsu]] as [$targetLesson, $trainer]) {
            $this->pauseLesson($targetLesson, $trainer)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');
        }

        $this->assertEquals([null, null], [$lesson->fresh()->paused_at, $seolleungLesson->fresh()->paused_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_멈춘_동안_세트를_완료하면_수업_시간을_다시_센다()
    {
        // 회원 운동 세트 완료와 같다
        $lesson = $this->createStartedLesson();
        $this->travel(10)->minutes();
        $this->pauseLesson($lesson)->assertStatus(200);
        $this->travel(4)->minutes();

        $this->completeSet($lesson, $this->getRoutineSetIds()[0])
            ->assertStatus(200)
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 600);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => null, 'paused_seconds' => 240]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_멈춘_채로_수업을_끝내면_멈춘_시간을_빼고_수업_시간이_남는다()
    {
        // 30분 수업하고 20분 멈춘 뒤 끝냈다. 수업 시간은 30분이고, 끝난 수업은 멈춘 시각이 비어 있다
        $this->fakeFcm();
        $lesson = $this->createStartedLesson();
        $this->travel(30)->minutes();
        $this->pauseLesson($lesson)->assertStatus(200);
        $this->travel(20)->minutes();

        $this->endLesson($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::COMPLETED)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:40:00')
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 1800)
            ->assertJsonPath('data.duration_minutes', 30);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => null, 'paused_seconds' => 1200]);

        // 회원 마이피티 지난 수업도 같은 수업 시간이다
        $this->getUserLessons(['status' => LessonStatus::COMPLETED])->assertJsonPath('data.0.duration_minutes', 30);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_멈춘_수업을_진행_중이_아니게_바꾸면_멈춘_시간을_더하고_멈춤을_푼다()
    {
        $lesson = $this->createStartedLesson();
        $this->travel(30)->minutes();
        $this->pauseLesson($lesson)->assertStatus(200);
        $this->travel(10)->minutes();

        // 진행 중 그대로 예정 시각이나 메모만 고치면 멈춘 채로 둔다
        $this->updateAdminLessonStatus($lesson->fresh(), LessonStatus::IN_PROGRESS, ['memo' => '관리자 메모'])->assertStatus(200);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => '2026-05-12 19:20:00', 'paused_seconds' => 0]);

        $this->updateAdminLessonStatus($lesson->fresh(), LessonStatus::COMPLETED)
            ->assertStatus(200)
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.duration_minutes', 30);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'paused_at' => null, 'paused_seconds' => 600, 'ended_at' => '2026-05-12 19:30:00']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_멈춘_수업을_예정이나_취소로_바꿔도_멈춘_시간을_더하고_멈춤을_푼다()
    {
        foreach ([LessonStatus::SCHEDULED, LessonStatus::CANCELED] as $status) {
            $this->travelTo(Carbon::parse('2026-05-12 18:50:00'));
            $lesson = $this->createStartedLesson();
            $this->travel(10)->minutes();
            $this->pauseLesson($lesson)->assertStatus(200);
            $this->travel(5)->minutes();

            $this->updateAdminLessonStatus($lesson->fresh(), $status)->assertStatus(200)->assertJsonPath('data.paused_at', null);
            $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => $status, 'paused_at' => null, 'paused_seconds' => 300]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다시_시작한_수업은_지난_시작의_멈춘_시간을_비운다()
    {
        // 관리자가 진행 중 수업을 예정으로 되돌리고 일지를 지운 뒤 트레이너가 다시 시작한 경우
        $lesson = $this->createLesson(['started_at' => '2026-05-12 18:00:00', 'paused_seconds' => 300]);

        $this->startLesson($lesson)->assertStatus(200)->assertJsonPath('data.elapsed_seconds', 0);
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'started_at' => '2026-05-12 18:50:00', 'paused_at' => null, 'paused_seconds' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업을_종료할_수_있다()
    {
        $lesson = $this->createStartedLesson();
        $routineSetIds = $this->getRoutineSetIds();
        $this->completeSet($lesson, $routineSetIds[0], ['weight' => 60, 'reps' => 12])->assertStatus(200);

        $this->travel(58)->minutes();

        $this->endLesson($lesson)
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::COMPLETED)
            ->assertJsonPath('data.started_at', '2026-05-12 18:50:00')
            ->assertJsonPath('data.ended_at', '2026-05-12 19:48:00')
            ->assertJsonPath('data.duration_minutes', 58)
            // 끝내지 않은 세트는 기록 없이 남는다
            ->assertJsonPath('data.journal.current_routine_set_id', $routineSetIds[1]);

        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::COMPLETED, 'ended_at' => '2026-05-12 19:48:00']);
        $this->assertEquals(1, LessonJournalSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업을_종료할_때_트레이너_명부_행_수업_센터_순서로_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 수업, 센터다 (수업 시작, 예약 수락과 같다). 수업 종료 카드의 대화를 열 때 다시 잡는 트레이너, 명부 행이 수업 뒤에 오지 않는다.
        // 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lesson = $this->createStartedLesson();
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->leeJihoon, $lesson, $this->gangnam], [Conversation::class]);

        $this->endLesson($lesson)->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'Lesson', 'Center', 'new Conversation'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_수업을_끝내면_회원과의_대화에_수업_종료_카드가_들어간다()
    {
        $this->fakeFcm();
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();
        $conversation = $this->createUserTrainerConversation($this->leeJihoon, $this->kimMinsu);
        $choiSeoyeon = $this->createTrainer('최서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $choiSeoyeonConversation = $this->createUserTrainerConversation($this->leeJihoon, $choiSeoyeon);
        Message::factory()->for($choiSeoyeon, 'sender')->create(['conversation_id' => $choiSeoyeonConversation->id, 'body' => '네 그때 뵙겠습니다 😊']);
        $lesson = $this->createStartedLesson();

        $this->endLesson($lesson)->assertStatus(200);

        // 이미 있던 이지훈과 김민수 대화에 수업 트레이너가 보낸 PT 수업 종료 카드가 들어간다
        $message = Message::query()->where('type', MessageType::LESSON_ENDED)->sole();
        $this->assertEquals([$conversation->id, $this->kimMinsu->getMorphClass(), $this->kimMinsu->id, $lesson->id, null], [
            $message->conversation_id, $message->sender_type, $message->sender_id, $message->lesson_id, $message->body,
        ]);
        $this->assertEquals(2, Conversation::query()->where('center_user_id', $this->leeJihoon->id)->count());

        // 회원 대화 목록 맨 위에 오고 회원 쪽 읽지 않은 수가 1 늘어난다
        $first = $this->actingAs($this->user)->json('get', '/api/conversations')->assertStatus(200)->json('data.0');
        $this->assertEquals([$conversation->id, MessageType::LESSON_ENDED, 1], [$first['id'], $first['latest_message']['type'], $first['unread_count']]);

        // 메시지 푸시 대신 수업 종료 알림이 알림 목록에 남고 같은 문구로 푸시가 간다. 누르면 그 대화로 간다 (Figma 푸시 · PT 수업 종료 1:5744)
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals(['PT 수업이 끝났어요', '김민수 트레이너와의 수업은 어땠나요?', "/messages/{$conversation->id}"], [$push['notification']['title'], $push['notification']['body'], $push['data']['url']]);
        $notification = Notification::query()->where('type', NotificationType::LESSON_ENDED)->sole();
        $this->assertEquals(
            [NotificationType::LESSON_ENDED, 'PT 수업이 끝났어요', '김민수 트레이너와의 수업은 어땠나요?', $conversation->getMorphClass(), $conversation->id],
            [$notification->type, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );
        // 수업 종료 알림과 수업 확인 요청
        Http::assertSentCount(2);

        // 대화가 없던 트레이너의 수업이면 대화를 연다
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $leeJiwonLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], null, $leeJiwon);
        $this->startLesson($leeJiwonLesson, $this->createFocusedRoutine($this->leeJihoon, [], $leeJiwon), $leeJiwon)->assertStatus(200);
        $this->endLesson($leeJiwonLesson, $leeJiwon)->assertStatus(200);

        $this->assertEquals(1, Conversation::query()->where('trainer_id', $leeJiwon->id)->where('center_user_id', $this->leeJihoon->id)->sole()->messages()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 앱에_연동되지_않은_회원의_수업이_끝나면_수업_종료_카드를_만들지_않는다()
    {
        $this->fakeFcm();
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'name' => '송예진']);
        $unlinkedLesson = $this->createStartedLesson([], $unlinked);

        // 수업 종료는 그대로 되고 대화와 메시지가 생기지 않는다
        $this->endLesson($unlinkedLesson)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::COMPLETED);
        $this->assertEquals(0, Conversation::query()->where('center_user_id', $unlinked->id)->count());
        $this->assertEquals(0, Message::query()->count());

        // 탈퇴한 회원은 명부 행 user_id 가 남아 수업 종료 카드를 만든다. 알림과 푸시는 탈퇴한 계정이라 가지 않는다 (정해야할것 08-H)
        PushToken::factory()->for($this->user, 'account')->create();
        $withdrawnLesson = $this->createStartedLesson();
        $this->user->withdraw(null);

        $this->endLesson($withdrawnLesson)->assertStatus(200);

        $this->assertEquals(MessageType::LESSON_ENDED, Message::query()->where('lesson_id', $withdrawnLesson->id)->sole()->type);
        $this->assertEquals($this->leeJihoon->id, Conversation::query()->where('trainer_id', $this->kimMinsu->id)->sole()->center_user_id);
        Http::assertSentCount(0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_수업을_종료할_수_없다()
    {
        $lesson = $this->createStartedLesson();
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => '2026-05-12 18:00:00'], $seolleungCenterUser);

        foreach ([[$lesson, $this->parkJungho], [$seolleungLesson, $this->kimMinsu]] as [$targetLesson, $trainer]) {
            $this->endLesson($targetLesson, $trainer)->assertStatus(403)->assertJsonPath('message', '본인 수업이 아닙니다.');
        }

        $this->assertEquals([LessonStatus::IN_PROGRESS, LessonStatus::IN_PROGRESS], [$lesson->fresh()->status, $seolleungLesson->fresh()->status]);
        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_진행_중이_아닌_수업을_종료할_수_없다()
    {
        foreach ([$this->createLesson(), $this->createCompletedLesson(), $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => '2026-05-12 21:00:00'])] as $lesson) {
            $this->endLesson($lesson)->assertStatus(403)->assertJsonPath('message', '진행 중인 수업이 아닙니다.');
        }

        // 두 번 눌러도 수업 종료 카드는 하나다. 두 번째 종료는 수업 행을 잡은 뒤 상태 확인에서 막힌다
        $this->fakeFcm();
        $lesson = $this->createStartedLesson();
        $this->endLesson($lesson)->assertStatus(200);
        $this->endLesson($lesson)->assertStatus(403)->assertJsonPath('message', '진행 중인 수업이 아닙니다.');

        $this->assertEquals(1, Message::query()->where('lesson_id', $lesson->id)->where('type', MessageType::LESSON_ENDED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_진행_중으로_되돌린_수업을_다시_끝내도_수업_종료_카드는_하나다()
    {
        // 관리자가 끝난 수업을 진행 중으로 되돌린 뒤 트레이너가 다시 끝내도 같은 수업의 수업 종료 카드와 알림 푸시는 한 번이다
        $this->fakeFcm();
        PushToken::factory()->for($this->user, 'account')->create();
        $lesson = $this->createStartedLesson();
        $this->endLesson($lesson)->assertStatus(200);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::IN_PROGRESS,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ])->assertStatus(200);
        $this->endLesson($lesson)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::COMPLETED);

        $this->assertEquals(1, Message::query()->where('lesson_id', $lesson->id)->where('type', MessageType::LESSON_ENDED)->count());
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::LESSON_ENDED)->count());
        // 수업 종료 1번, 다시 끝낼 때마다 수업 확인 요청
        Http::assertSentCount(3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_수업_API를_쓸_수_없다()
    {
        // 회원 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $lesson = $this->createLesson();

        $this->actingAs($this->user)->json('get', '/api/trainer/lessons')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->user)->json('patch', "/api/trainer/lessons/{$lesson->id}/start", ['routine_id' => $this->routine->id])->assertStatus(401);
        $this->actingAs($this->user)->json('post', "/api/trainer/lessons/{$lesson->id}/pause")->assertStatus(401);
        $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_수업_목록을_필터와_정렬로_조회할_수_있다()
    {
        $evening = $this->createLesson(['created_at' => '2026-05-10 09:00:00']);
        $morning = $this->createCompletedLesson(['created_at' => '2026-05-11 09:00:00']);
        $parkJunghoLesson = $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00', 'created_at' => '2026-05-09 09:00:00'], $this->parkJiyoung, $this->parkJungho);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']);
        $seolleungLesson = $this->createLesson(['scheduled_started_at' => '2026-05-14 10:00:00', 'status' => LessonStatus::CANCELED, 'created_at' => '2026-05-08 09:00:00'], $seolleungCenterUser);

        $this->actingAs($this->admin, 'admin');
        $getIds = fn (array $query = []) => $this->idsOf($this->json('get', '/api/admin/lessons', $query));

        // 처음 값은 최근에 만든 수업부터다
        $this->assertEquals([$morning->id, $evening->id, $parkJunghoLesson->id, $seolleungLesson->id], $getIds());
        $this->assertEquals([$seolleungLesson->id], $getIds(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$parkJunghoLesson->id], $getIds(['trainer_id' => $this->parkJungho->id]));
        $this->assertEquals([$morning->id, $evening->id], $getIds(['center_user_id' => $this->leeJihoon->id]));
        $this->assertEquals([$morning->id], $getIds(['status' => LessonStatus::COMPLETED]));
        // 기간은 예정 시작 시각 기준이고 끝 날짜는 그날 23:59:59 까지다
        $this->assertEquals([$morning->id, $evening->id], $getIds(['started_at' => '2026-05-12', 'ended_at' => '2026-05-12']));
        $this->assertEquals([$morning->id, $evening->id, $parkJunghoLesson->id, $seolleungLesson->id], $getIds(['order_by' => 'scheduled_started_at', 'order_direction' => 'asc']));

        $response = $this->json('get', '/api/admin/lessons', ['trainer_id' => $this->parkJungho->id])->assertStatus(200);
        $this->assertEquals(['박*영', '박정호'], [$response->json('data.0.center_user.name'), $response->json('data.0.trainer.name')]);

        $this->json('get', '/api/admin/lessons', ['order_by' => 'memo'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_수업_상세를_조회할_수_있다()
    {
        $lesson = $this->createCompletedLesson();
        $journal = $this->createWrittenJournal($lesson);

        $data = $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/lessons/{$lesson->id}")->assertStatus(200)->json('data');

        $this->assertEquals(['이*훈', '김민수', '여름맞이 특가 PT 30회권'], [$data['center_user']['name'], $data['trainer']['name'], $data['pt_ticket']['name']]);
        $this->assertEquals([StringUtils::maskContact($this->leeJihoon->contact), $this->kimMinsu->contact], [$data['center_user']['contact'], $data['trainer']['contact']]);
        $this->assertEquals([$journal->id, $journal->written_at], [$data['journal']['id'], $data['journal']['written_at']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_수업_상태와_예정_시각을_수정할_수_있다()
    {
        // 탈퇴 처리한 트레이너의 진행 중 수업처럼 끝낼 사람이 없는 수업을 바로잡는다
        $lesson = $this->createStartedLesson();
        $this->actingAs($this->admin, 'admin');

        $this->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::COMPLETED,
            'scheduled_started_at' => '2026-05-12 19:30',
            'scheduled_ended_at' => '2026-05-12 20:30',
            'center_user_id' => $this->parkJiyoung->id,
            'trainer_id' => $this->parkJungho->id,
            'round' => 1,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::COMPLETED)
            ->assertJsonPath('data.scheduled_started_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.scheduled_ended_at', '2026-05-12 20:30:00');

        $this->assertDatabaseHas('lessons', [
            'id' => $lesson->id,
            'status' => LessonStatus::COMPLETED,
            'scheduled_started_at' => '2026-05-12 19:30:00',
            'scheduled_ended_at' => '2026-05-12 20:30:00',
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'round' => 11,
        ]);

        $invalidValues = [
            ['status' => 'DONE'],
            ['status' => null],
            ['scheduled_ended_at' => '2026-05-12 19:00'],
        ];
        foreach ($invalidValues as $invalidValue) {
            $this->json('patch', "/api/admin/lessons/{$lesson->id}", [
                'status' => LessonStatus::CANCELED,
                'scheduled_started_at' => '2026-05-12 19:30',
                'scheduled_ended_at' => '2026-05-12 20:30',
                ...$invalidValue,
            ])->assertStatus(422)->assertJsonValidationErrors(array_key_first($invalidValue));
        }
        $this->assertEquals(LessonStatus::COMPLETED, $lesson->fresh()->status);
    }

    // 회원이 승인 뒤 취소한 수업 (신청 CANCELED). 기본은 늦은 취소다
    private function createUserCanceledLesson(array $attributes = []): Lesson
    {
        $lesson = $this->createLesson(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 1, ...$attributes]);
        $ptBooking = PtBooking::factory()->canceled()->create([
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_ticket_id' => $lesson->pt_ticket_id,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'responded_at' => '2026-05-11 09:00:00',
        ]);
        $lesson->update(['pt_booking_id' => $ptBooking->id]);

        return $lesson;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원이_취소한_수업의_상태를_바꿀_수_없다()
    {
        // 상태를 되돌리면 신청은 취소로 남고 돌려준 무료 체험 이용권은 지운 채 수업만 살아난다. 늦은 취소 불이익은 is_late_canceled 로 없앤다 (07, 정해야할것 07-17)
        $lesson = $this->createUserCanceledLesson();
        $this->actingAs($this->admin, 'admin');
        $data = ['scheduled_started_at' => $lesson->scheduled_started_at, 'scheduled_ended_at' => $lesson->scheduled_ended_at];

        foreach ([LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED] as $status) {
            $this->json('patch', "/api/admin/lessons/{$lesson->id}", [...$data, 'status' => $status])
                ->assertStatus(403)
                ->assertJsonPath('message', '회원이 취소한 수업은 상태를 바꿀 수 없습니다.');
        }
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 1]);

        $this->json('patch', "/api/admin/lessons/{$lesson->id}", [...$data, 'status' => LessonStatus::CANCELED])
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::CANCELED)
            ->assertJsonPath('data.is_late_canceled', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원의_늦은_취소_표시를_지울_수_있다()
    {
        // 늦은 취소 불이익을 없앤다. 이용권 횟수가 돌아오고 뒤 회차가 당겨진다 (정해야할것 07-17)
        $lesson = $this->createUserCanceledLesson(['round' => 1]);
        $nextLesson = Lesson::factory()->for($lesson->ptTicket)->create(['round' => 2]);
        $this->assertEquals(28, $lesson->ptTicket->getRemainingCount());
        $this->actingAs($this->admin, 'admin');
        $data = ['status' => LessonStatus::CANCELED, 'scheduled_started_at' => $lesson->scheduled_started_at, 'scheduled_ended_at' => $lesson->scheduled_ended_at];

        $this->json('patch', "/api/admin/lessons/{$lesson->id}", [...$data, 'is_late_canceled' => 0])
            ->assertStatus(200)
            ->assertJsonPath('data.status', LessonStatus::CANCELED)
            ->assertJsonPath('data.is_late_canceled', 0);

        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
        $this->assertEquals(29, $lesson->ptTicket->fresh()->getRemainingCount());
        $this->assertEquals(1, $nextLesson->fresh()->round);

        // 취소하지 않은 수업은 늦은 취소로 둘 수 없다. 형식이 틀린 값은 받지 않는다
        $scheduled = $this->createLesson();
        $this->json('patch', "/api/admin/lessons/{$scheduled->id}", [...$data, 'status' => LessonStatus::SCHEDULED, 'is_late_canceled' => 1])
            ->assertStatus(403)
            ->assertJsonPath('message', '취소한 수업만 늦은 취소로 둘 수 있습니다.');
        $this->json('patch', "/api/admin/lessons/{$scheduled->id}", [...$data, 'is_late_canceled' => 'late'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_late_canceled');
        $this->assertDatabaseHas('lessons', ['id' => $scheduled->id, 'status' => LessonStatus::SCHEDULED, 'is_late_canceled' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_수업을_취소하면_뒤_회차가_하나씩_당겨진다()
    {
        // 관리자 취소도 이용권 횟수를 돌려준다. 회원의 제때 취소와 같이 뒤 회차를 당겨 다음 수업 회차(횟수를 쓴 수업 수 + 1)와 겹치지 않게 한다
        $first = $this->createLesson(['round' => 1]);
        $ptTicket = $first->ptTicket;
        $second = Lesson::factory()->for($ptTicket)->create(['round' => 2, 'scheduled_started_at' => '2026-05-14 10:00:00', 'scheduled_ended_at' => '2026-05-14 11:00:00']);
        $third = Lesson::factory()->for($ptTicket)->completed()->create(['round' => 3]);
        $this->actingAs($this->admin, 'admin');
        $update = fn (Lesson $lesson, string $status) => $this->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => $status,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ]);
        $roundsOf = fn () => [$first->fresh()->round, $second->fresh()->round, $third->fresh()->round];

        $update($first, LessonStatus::CANCELED)->assertStatus(200);
        $this->assertEquals([1, 1, 2], $roundsOf());

        // 취소를 되돌린 수업은 그 사이 다른 수업이 회차를 받았을 수 있어 마지막 회차 뒤에 붙는다
        $update($first, LessonStatus::SCHEDULED)->assertStatus(200)->assertJsonPath('data.round', 3);
        $this->assertEquals([3, 1, 2], $roundsOf());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_수업_시각을_바꾸면_기다리던_변경_요청은_끝난다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => today()->addDay()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $requestId = DB::table('lesson_requests')->insertGetId([
            'center_id' => $lesson->center_id, 'type' => 'CANCEL', 'lesson_id' => $lesson->id,
            'center_user_id' => $lesson->center_user_id, 'trainer_id' => $lesson->trainer_id, 'status' => 'PENDING',
        ]);

        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED, [
            'scheduled_started_at' => today()->addDays(2)->setTime(9, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s'),
        ])->assertStatus(200);

        $this->assertDatabaseHas('lesson_requests', ['id' => $requestId, 'status' => 'REJECTED']);
    }

    private function updateAdminLessonStatus(Lesson $lesson, string $status, array $overrides = [])
    {
        return $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => $status,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
            ...$overrides,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_시작한_적_없는_수업을_진행_중으로_바꿀_수_없다()
    {
        // 트레이너앱 수업 진행 화면은 started_at 으로 걸린 시간을 그려서, 비어 있으면 화면이 열리지 않고 수업을 끝낼 수 없다
        $lesson = $this->createLesson(['scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);

        $this->updateAdminLessonStatus($lesson, LessonStatus::IN_PROGRESS)
            ->assertStatus(403)
            ->assertJsonPath('message', '시작한 적 없는 수업은 진행 중으로 바꿀 수 없습니다.');
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::SCHEDULED, 'started_at' => null]);

        // 시작했던 수업은 진행 중으로 되돌릴 수 있고, 끝난 시각을 비운다
        $started = $this->createStartedLesson();
        $startedAt = $started->started_at;
        $this->updateAdminLessonStatus($started, LessonStatus::COMPLETED)->assertStatus(200);
        $this->updateAdminLessonStatus($started, LessonStatus::IN_PROGRESS)->assertStatus(200)->assertJsonPath('data.status', LessonStatus::IN_PROGRESS);
        $this->assertDatabaseHas('lessons', ['id' => $started->id, 'started_at' => $startedAt, 'ended_at' => null]);

        // 트레이너는 진행 중 수업이 하나뿐이다 (트레이너의 수업 시작과 같다)
        $otherStarted = Lesson::factory()->for($started->ptTicket)->create([
            'round' => 12,
            'status' => LessonStatus::COMPLETED,
            'scheduled_started_at' => today()->setTime(7, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->setTime(8, 0)->format('Y-m-d H:i:s'),
            'started_at' => today()->setTime(7, 0)->format('Y-m-d H:i:s'),
            'ended_at' => today()->setTime(8, 0)->format('Y-m-d H:i:s'),
        ]);
        $this->updateAdminLessonStatus($otherStarted, LessonStatus::IN_PROGRESS)
            ->assertStatus(403)
            ->assertJsonPath('message', Lesson::IN_PROGRESS_EXISTS_MESSAGE);
        $this->assertEquals(LessonStatus::COMPLETED, $otherStarted->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_완료로_바꾼_수업은_시작과_종료_시각이_채워진다()
    {
        // 걸린 시간과 수업일지 미작성 알림(08-G)이 started_at, ended_at 을 본다
        // 진행 중이던 수업은 지금 끝난다
        $started = $this->createStartedLesson();
        $startedAt = $started->started_at;
        $this->updateAdminLessonStatus($started, LessonStatus::COMPLETED)->assertStatus(200);
        $started->refresh();
        $this->assertEquals($startedAt, $started->started_at);
        $this->assertEquals(now()->format('Y-m-d H:i'), Carbon::parse($started->ended_at)->format('Y-m-d H:i'));

        // 시작하지 않은 수업은 예정 시각대로 진행한 것으로 둔다
        $lesson = $this->createLesson(['scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $this->updateAdminLessonStatus($lesson, LessonStatus::COMPLETED)->assertStatus(200);
        $this->assertDatabaseHas('lessons', [
            'id' => $lesson->id,
            'status' => LessonStatus::COMPLETED,
            'started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s'),
            'ended_at' => today()->setTime(10, 0)->format('Y-m-d H:i:s'),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_쓸_수_없는_이용권의_취소한_수업을_되살릴_수_없다()
    {
        // 되살리거나 늦은 취소로 두면 이용권 횟수를 다시 쓴다. 남은 횟수가 없거나 환불한 이용권이면 막는다 (트레이너 수락과 같은 확인)
        $lesson = $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $ptTicket = $lesson->ptTicket;
        $ptTicket->update(['lesson_count' => 1]);
        Lesson::factory()->for($ptTicket)->create([
            'round' => 1,
            'scheduled_started_at' => today()->setTime(12, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->setTime(13, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', PtBooking::NO_REMAINING_MESSAGE);
        $this->updateAdminLessonStatus($lesson, LessonStatus::CANCELED, ['is_late_canceled' => 1])->assertStatus(403)->assertJsonPath('message', PtBooking::NO_REMAINING_MESSAGE);

        $ptTicket->update(['lesson_count' => 30, 'refunded_at' => now()->format('Y-m-d H:i:s')]);
        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', '환불한 이용권입니다.');
        $this->assertDatabaseHas('lessons', ['id' => $lesson->id, 'status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_끝나지_않은_수업을_이용권_기간_밖으로_옮길_수_없다()
    {
        // 관리자 이용권 기간 수정이 기간 밖 예정 수업을 막는 것과 같은 기준이다. 옮기면 그 뒤로 그 이용권 기간을 그대로 저장해도 막힌다
        $lesson = $this->createLesson(['scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $ptTicket = $lesson->ptTicket;
        $ptTicket->update(['started_on' => today()->subMonth()->toDateString(), 'expired_on' => today()->addDays(5)->toDateString()]);
        $outsideStartedAt = today()->addDays(10)->setTime(9, 0);
        $outsideTimes = [
            'scheduled_started_at' => $outsideStartedAt->format('Y-m-d H:i'),
            'scheduled_ended_at' => $outsideStartedAt->copy()->addHour()->format('Y-m-d H:i'),
        ];

        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED, $outsideTimes)
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE);

        // 기간 밖의 취소 수업을 되살리는 것도 막는다
        $canceled = Lesson::factory()->for($ptTicket)->create([
            'round' => 12,
            'status' => LessonStatus::CANCELED,
            'scheduled_started_at' => $outsideStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $outsideStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
        ]);
        $this->updateAdminLessonStatus($canceled, LessonStatus::SCHEDULED)
            ->assertStatus(403)
            ->assertJsonPath('message', PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE);

        // 끝난 수업의 시각은 기간 밖으로도 바로잡을 수 있다
        $this->updateAdminLessonStatus($lesson, LessonStatus::COMPLETED, $outsideTimes)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_늦은_취소나_완료_수업을_쓸_수_없는_이용권의_예정_수업으로_되돌릴_수_없다()
    {
        // 늦은 취소와 완료 수업은 이미 횟수를 쓴 수업이라 횟수를 다시 쓰지 않는다. 그래도 예정, 진행 중으로 들어가면 이용권이 살아 있고 기간 안이어야 한다
        // 대표 환불은 예정 수업만 취소해서 환불한 이용권에도 늦은 취소, 완료 수업이 남는다
        $lateCanceled = $this->createLesson(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 1, 'scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $ptTicket = $lateCanceled->ptTicket;
        $ptTicket->update(['refunded_at' => now()->format('Y-m-d H:i:s')]);

        $this->updateAdminLessonStatus($lateCanceled, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', '환불한 이용권입니다.');

        // 지운 이용권은 관리자에게 맞는 문구로 알린다 (트레이너 수락의 '예약할 수 없는 상품입니다.' 가 아니다)
        $ptTicket->update(['refunded_at' => null]);
        $ptTicket->delete();
        $this->updateAdminLessonStatus($lateCanceled, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', '삭제한 이용권입니다.');
        $this->assertEquals(LessonStatus::CANCELED, $lateCanceled->fresh()->status);

        // 이용권 기간 밖의 완료 수업도 예정으로 되돌릴 수 없다
        $completed = $this->createLesson(['status' => LessonStatus::COMPLETED, 'scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $completed->ptTicket->update(['started_on' => today()->addDay()->toDateString(), 'expired_on' => today()->addMonth()->toDateString()]);
        $this->updateAdminLessonStatus($completed, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE);
        $this->assertEquals(LessonStatus::COMPLETED, $completed->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너의_다른_수업과_겹치게_수업을_바꿀_수_없다()
    {
        // 트레이너 수락과 같이 같은 트레이너의 취소하지 않은 수업과 시각이 겹치면 막는다 (다른 센터 수업 포함)
        $lesson = $this->createLesson(['scheduled_started_at' => today()->setTime(9, 0)->format('Y-m-d H:i:s')]);
        $this->createLesson(['scheduled_started_at' => today()->setTime(12, 0)->format('Y-m-d H:i:s')]);

        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED, [
            'scheduled_started_at' => today()->setTime(11, 30)->format('Y-m-d H:i'),
            'scheduled_ended_at' => today()->setTime(12, 30)->format('Y-m-d H:i'),
        ])->assertStatus(403)->assertJsonPath('message', '같은 시간에 다른 수업이 있습니다.');

        // 그 시각의 수업을 되살리는 것도 막는다
        $canceled = $this->createLesson(['status' => LessonStatus::CANCELED, 'scheduled_started_at' => today()->setTime(12, 0)->format('Y-m-d H:i:s')]);
        $this->updateAdminLessonStatus($canceled, LessonStatus::SCHEDULED)->assertStatus(403)->assertJsonPath('message', '같은 시간에 다른 수업이 있습니다.');

        // 겹치지 않는 시각으로는 바꿀 수 있다
        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED, [
            'scheduled_started_at' => today()->setTime(13, 0)->format('Y-m-d H:i'),
            'scheduled_ended_at' => today()->setTime(14, 0)->format('Y-m-d H:i'),
        ])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_아니면_관리자_수업_API를_쓸_수_없다()
    {
        $lesson = $this->createLesson();

        foreach ([$this->user, $this->kimMinsu] as $account) {
            $this->actingAs($account)->json('get', '/api/admin/lessons')->assertStatus(401);
            $this->actingAs($account)->json('patch', "/api/admin/lessons/{$lesson->id}", ['status' => LessonStatus::CANCELED])->assertStatus(401);
        }

        $this->assertEquals(LessonStatus::SCHEDULED, $lesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회차를_조회할_수_있다()
    {
        // 전체 일정 "11회차", 신규 회원의 첫 수업은 1회차다 (NEW 뱃지)
        $this->createLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00', 'round' => 1], $this->parkJiyoung);

        $this->assertEquals([1, 11], collect($this->getTrainerLessons(['date' => '2026-05-12'])->json('data'))->pluck('round')->all());
        $this->getUserLessons()->assertJsonPath('data.0.round', 11);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_예정_시작_종료_시각을_조회할_수_있다()
    {
        $this->createLesson();

        $this->getTrainerLessons()
            ->assertJsonPath('data.0.scheduled_started_at', '2026-05-12 19:00:00')
            ->assertJsonPath('data.0.scheduled_ended_at', '2026-05-12 20:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_실제_시작_종료_시각을_조회할_수_있다()
    {
        // 시작 전에는 비어 있고, 수업 시작과 수업 종료하기가 채운다
        $lesson = $this->createLesson();
        $this->getTrainerLessons()->assertJsonPath('data.0.started_at', null)->assertJsonPath('data.0.ended_at', null);

        $this->startLesson($lesson)->assertStatus(200);
        $this->travel(62)->minutes();
        $this->endLesson($lesson)->assertStatus(200);

        $this->getTrainerLessons()->assertJsonPath('data.0.started_at', '2026-05-12 18:50:00')->assertJsonPath('data.0.ended_at', '2026-05-12 19:52:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_상태를_조회할_수_있다()
    {
        $this->createCompletedLesson();
        $this->createStartedLesson();
        $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung);

        $this->assertEquals(
            [LessonStatus::COMPLETED, LessonStatus::IN_PROGRESS, LessonStatus::SCHEDULED],
            collect($this->getTrainerLessons(['date' => '2026-05-12'])->json('data'))->pluck('status')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_메모를_조회할_수_있다()
    {
        $this->createLesson(['memo' => '허리가 자꾸 뒤로 빠짐']);

        $this->getTrainerLessons()->assertJsonPath('data.0.memo', '허리가 자꾸 뒤로 빠짐');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_관리자는_트레이너의_수업_메모를_볼_수_없다()
    {
        // 수업 메모는 트레이너가 수업 중에 남기는 메모라 트레이너, 관리자 경로에만 내려간다 (회원 수업 목록, 수업일지확인, 알림 화면 다가오는 일정에는 없다)
        $completed = $this->createCompletedLesson(['memo' => '허리가 자꾸 뒤로 빠짐']);
        $this->createWrittenJournal($completed);
        $upcoming = $this->createLesson(['memo' => '다음 수업 코어 보강']);

        $this->assertArrayNotHasKey('memo', $this->getUserLessons()->assertStatus(200)->json('data.0'));
        $this->assertArrayNotHasKey('memo', $this->actingAs($this->user)->json('get', "/api/lessons/{$completed->id}")->assertStatus(200)->json('data'));
        $upcomingLesson = $this->actingAs($this->user)->json('get', '/api/notifications/summary')->assertStatus(200)->json('data.upcoming_lesson');
        $this->assertEquals($upcoming->id, $upcomingLesson['id']);
        $this->assertArrayNotHasKey('memo', $upcomingLesson);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$upcoming->id}")->assertStatus(200)->assertJsonPath('data.memo', '다음 수업 코어 보강');
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/lessons/{$completed->id}")->assertStatus(200)->assertJsonMissingPath('data.memo');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_시간을_조회할_수_있다()
    {
        // 시작부터 종료까지에서 일시정지한 시간을 뺀 분이다 (정해야할것 확정된 것 08-D). 진행 중이면 null
        $completed = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-11 19:00:00', 'ended_at' => '2026-05-11 19:58:00']);
        $paused = $this->createCompletedLesson(['scheduled_started_at' => '2026-05-10 19:00:00', 'ended_at' => '2026-05-10 19:58:00', 'paused_seconds' => 600]);
        $inProgress = $this->createStartedLesson();

        $rows = collect($this->getTrainerLessons()->json('data'))->keyBy('id');
        $this->assertEquals([58, 48, null], [$rows[$completed->id]['duration_minutes'], $rows[$paused->id]['duration_minutes'], $rows[$inProgress->id]['duration_minutes']]);
        $this->getUserLessons(['status' => LessonStatus::COMPLETED])->assertJsonPath('data.0.duration_minutes', 58);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_회원을_조회할_수_있다()
    {
        // 명부 행을 soft delete 해도 이름이 보인다 (수업의 centerUser 관계가 withTrashed)
        $lesson = $this->createLesson();
        $this->leeJihoon->delete();

        $centerUser = $this->getTrainerLessons()->assertStatus(200)->json('data.0.center_user');
        $this->assertEquals([$this->leeJihoon->id, '이지훈'], [$centerUser['id'], $centerUser['name']]);
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/lessons/{$lesson->id}")->assertStatus(200)->assertJsonPath('data.center_user.name', '이지훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_트레이너를_조회할_수_있다()
    {
        // 관리자가 탈퇴 처리(soft delete)한 트레이너도 회원 수업 목록, 마이피티, 수업일지에서 이름이 보인다. 회원 경로라 연락처는 없다
        $lesson = $this->createCompletedLesson();
        $this->createWrittenJournal($lesson);
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/trainers', ['ids' => [$this->kimMinsu->id]])->assertStatus(200);

        $trainer = $this->getUserLessons()->assertStatus(200)->json('data.0.trainer');
        $this->assertEquals([$this->kimMinsu->id, '김민수'], [$trainer['id'], $trainer['name']]);
        $this->assertNotNull($trainer['deleted_at']);
        $this->assertArrayNotHasKey('contact', $trainer);
        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}")->assertStatus(200)->assertJsonPath('data.trainer.name', '김민수');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_센터를_조회할_수_있다()
    {
        $this->createLesson();

        $this->getUserLessons()->assertJsonPath('data.0.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업일지를_조회할_수_있다()
    {
        // 시작한 수업은 일지가 있고 시작하지 않은 수업은 null 이다
        $started = $this->createStartedLesson();
        $notStarted = $this->createLesson(['scheduled_started_at' => '2026-05-12 21:00:00'], $this->parkJiyoung);

        $rows = collect($this->getTrainerLessons(['date' => '2026-05-12'])->json('data'))->keyBy('id');
        $this->assertEquals($started->journal->id, $rows[$started->id]['journal']['id']);
        $this->assertNull($rows[$notStarted->id]['journal']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자의_시각_변경과_취소는_승인된_신청을_옮기고_회원과_트레이너에게_알린다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => today()->addDays(2)->setTime(9, 0)->format('Y-m-d H:i:s'), 'scheduled_ended_at' => today()->addDays(2)->setTime(10, 0)->format('Y-m-d H:i:s')]);
        $ptBooking = PtBooking::factory()->create([
            'center_user_id' => $lesson->center_user_id,
            'trainer_id' => $lesson->trainer_id,
            'pt_ticket_id' => $lesson->pt_ticket_id,
            'status' => PtBookingStatus::ACCEPTED,
            'scheduled_started_at' => $lesson->scheduled_started_at,
            'scheduled_ended_at' => $lesson->scheduled_ended_at,
        ]);
        $lesson->update(['pt_booking_id' => $ptBooking->id]);
        $moved = ['scheduled_started_at' => today()->addDays(3)->setTime(9, 0)->format('Y-m-d H:i:s'), 'scheduled_ended_at' => today()->addDays(3)->setTime(10, 0)->format('Y-m-d H:i:s')];

        $this->updateAdminLessonStatus($lesson, LessonStatus::SCHEDULED, $moved)->assertStatus(200);
        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id, 'rescheduled_at' => null, ...$moved]);
        $this->assertSame(2, DB::table('notifications')->where('type', 'LESSON_RESCHEDULED')->count());

        $this->updateAdminLessonStatus($lesson, LessonStatus::CANCELED, $moved)->assertStatus(200);
        $this->assertSame(2, DB::table('notifications')->where('type', 'LESSON_CANCELED')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_완료로_바꾼_수업은_수업_종료_카드를_한_번_보낸다()
    {
        $lesson = $this->createLesson(['scheduled_started_at' => today()->subDay()->setTime(9, 0)->format('Y-m-d H:i:s'), 'scheduled_ended_at' => today()->subDay()->setTime(10, 0)->format('Y-m-d H:i:s')]);

        $this->updateAdminLessonStatus($lesson, LessonStatus::COMPLETED)->assertStatus(200);
        $this->updateAdminLessonStatus($lesson, LessonStatus::COMPLETED)->assertStatus(200);

        $this->assertSame(1, DB::table('messages')->where('lesson_id', $lesson->id)->where('type', 'LESSON_ENDED')->count());
    }
}
