<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Trainer;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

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
        $this->createLesson(['scheduled_started_at' => '2026-05-12 14:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 20:00:00']);
        $lateLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:30:00', 'round' => 7], $this->parkJiyoung);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:20:00', 'status' => LessonStatus::CANCELED]);
        $this->createLesson(['scheduled_started_at' => '2026-05-13 10:00:00']);
        $this->createLesson(['scheduled_started_at' => '2026-05-12 18:10:00'], null, $this->parkJungho);
        $seolleungLesson = $this->createLesson(['scheduled_started_at' => '2026-05-12 18:00:00'], CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'name' => '최유진']));

        $nextLesson = $this->getNextLesson();

        $this->assertEquals(
            [$lateLesson->id, LessonStatus::SCHEDULED, 7, '2026-05-12 18:30:00', '2026-05-12 19:30:00', $this->parkJiyoung->id, '박지영', 0],
            [$nextLesson['id'], $nextLesson['status'], $nextLesson['round'], $nextLesson['scheduled_started_at'], $nextLesson['scheduled_ended_at'], $nextLesson['center_user']['id'], $nextLesson['center_user']['name'], $nextLesson['is_start_missed']],
        );

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/centers/{$this->seolleung->id}/select")->assertStatus(200);

        $this->assertEquals($seolleungLesson->id, $this->getNextLesson()['id']);
    }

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
