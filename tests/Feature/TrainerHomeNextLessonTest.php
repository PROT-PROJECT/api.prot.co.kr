<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Trainer;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

/*
 * 03 트레이너앱 홈의 다음 수업 카드 (Figma 수정본 1:10657, 1:11230)와 오늘의 일정 '일지 작성' 표시 (수업 응답의 is_start_missed).
 * 지금은 2026년 5월 12일(화) 18:50 이고 김민수의 지금 센터는 강남점이다 (CreatesLessons)
 */
class TrainerHomeNextLessonTest extends BaseTestCase
{
    use CreatesLessons;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
    }

    private function getNextLesson()
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/home')->assertStatus(200)->json('data.next_lesson');
    }

    // 끝난 수업 (시작 시각에 시작해 58분 뒤에 끝냈다)
    private function createCompletedLessonAt(string $scheduledStartedAt): Lesson
    {
        return $this->createLesson([
            'scheduled_started_at' => $scheduledStartedAt,
            'started_at' => $scheduledStartedAt,
            'ended_at' => Carbon::parse($scheduledStartedAt)->addMinutes(58)->format('Y-m-d H:i:s'),
            'status' => LessonStatus::COMPLETED,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다음_수업은_오늘_예약_시간이_끝나지_않은_예정_수업_가운데_가장_빠른_수업이다()
    {
        $this->createCompletedLessonAt('2026-05-12 10:00:00');
        // 예약 시간(14:00 ~ 15:00)이 끝나도록 시작하지 않은 수업은 지난 수업이라 다음 수업이 아니다
        $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 20:00:00']);
        // 시작 시각(18:30)이 지났어도 예약 시간이 끝나기 전(19:30)이면 다음 수업이다
        $lateLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:30:00', 'round' => 7], $this->parkJiyoung);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:20:00', 'status' => LessonStatus::CANCELED]);
        $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00']);
        // 다른 트레이너의 수업과 지금 센터가 아닌 센터(짐무드 선릉점)의 수업
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:10:00'], null, $this->parkJungho);
        $seolleungLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:00:00'], CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']));

        $nextLesson = $this->getNextLesson();

        $this->assertEquals(
            [$lateLesson->id, LessonStatus::SCHEDULED, 7, '2026-05-12 18:30:00', '2026-05-12 19:30:00', $this->parkJiyoung->id, '박지영', 0],
            [$nextLesson['id'], $nextLesson['status'], $nextLesson['round'], $nextLesson['scheduled_started_at'], $nextLesson['scheduled_ended_at'], $nextLesson['center_user']['id'], $nextLesson['center_user']['name'], $nextLesson['is_start_missed']],
        );

        // 지금 센터를 짐무드 선릉점으로 바꾸면 그 센터의 수업이 다음 수업이다
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/centers/{$this->seolleung->id}/select")->assertStatus(200);

        $this->assertEquals($seolleungLesson->id, $this->getNextLesson()['id']);
    }

    // 진행 중 수업 (시작 시각에 시작했다)
    private function createInProgressLessonAt(string $scheduledStartedAt, ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        return $this->createLesson(['scheduled_started_at' => $scheduledStartedAt, 'started_at' => $scheduledStartedAt, 'status' => LessonStatus::IN_PROGRESS], $centerUser, $trainer);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 진행_중인_수업이_있으면_그_수업이_다음_수업이다()
    {
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:55:00'], $this->parkJiyoung);
        $startedLesson = $this->createStartedLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);

        $nextLesson = $this->getNextLesson();

        $this->assertEquals([$startedLesson->id, LessonStatus::IN_PROGRESS, '이지훈'], [$nextLesson['id'], $nextLesson['status'], $nextLesson['center_user']['name']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_트레이너나_지금_센터가_아닌_센터의_진행_중_수업은_다음_수업이_아니다()
    {
        $scheduledLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);
        $this->createInProgressLessonAt('2026-05-12 18:30:00', $this->parkJiyoung, $this->parkJungho);
        $this->createInProgressLessonAt('2026-05-12 18:40:00', CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']));

        $this->assertEquals($scheduledLesson->id, $this->getNextLesson()['id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 오늘_이전에_시작해_끝내지_않은_수업도_진행_중이면_다음_수업이다()
    {
        // 어제 시작하고 끝내지 않은 수업이 있으면 다른 수업을 시작할 수 없어(진행 중 수업은 하나) 홈에서 그 수업으로 돌아가게 둔다
        $this->createLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);
        $yesterdayLesson = $this->createInProgressLessonAt('2026-05-11 19:00:00', $this->parkJiyoung);

        $nextLesson = $this->getNextLesson();

        $this->assertEquals([$yesterdayLesson->id, LessonStatus::IN_PROGRESS, '2026-05-11 19:00:00'], [$nextLesson['id'], $nextLesson['status'], $nextLesson['scheduled_started_at']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 오늘_남은_예정_수업이_없으면_다음_수업은_null_이다()
    {
        $this->createCompletedLessonAt('2026-05-12 10:00:00');
        $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00']);

        $this->assertNull($this->getNextLesson());

        // 끝나는 시각과 지금이 같은 수업도 끝난 것으로 본다 (17:50 ~ 18:50)
        $this->createLesson(['scheduled_started_at' => '2026-05-12 17:50:00']);

        $this->assertNull($this->getNextLesson());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_응답은_예약_시간이_끝나도록_시작하지_않은_예정_수업을_표시한다()
    {
        $missedLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $endingNowLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 17:50:00'], $this->parkJiyoung);
        $lateLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:30:00'], $this->parkJiyoung);
        $completedLesson = $this->createCompletedLessonAt('2026-05-12 10:00:00');
        $startedLesson = $this->createStartedLesson(['scheduled_started_at' => '2026-05-12 19:00:00']);

        $lessons = collect($this->actingAs($this->kimMinsu)->json('get', '/api/trainer/lessons', ['date' => '2026-05-12'])->assertStatus(200)->json('data'))
            ->pluck('is_start_missed', 'id');

        $this->assertEquals(
            [$missedLesson->id => 1, $endingNowLesson->id => 1, $lateLesson->id => 0, $completedLesson->id => 0, $startedLesson->id => 0],
            $lessons->only([$missedLesson->id, $endingNowLesson->id, $lateLesson->id, $completedLesson->id, $startedLesson->id])->all(),
        );
    }
}
