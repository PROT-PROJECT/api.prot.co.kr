<?php

namespace Tests\Concerns;

use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Collection;

/*
 * 트레이너와 소속, 가능시간, 리뷰, 수업 만족도 만들기. 07 PT 예약(AvailabilitiesTest, PtBookingsTest), 10 PT 상품과 결제(PaymentsTest, PtProductsTest),
 * 06 트레이너 프로필과 리뷰(TrainersTest, TrainerProfilesTest, ReviewsTest, TrainerUsersTest) 테스트가 같이 쓴다
 */
trait CreatesTrainers
{
    /*
     * 센터마다 소속 상태를 준 트레이너 ([center_id => CenterTrainerStatus]). 지금 센터는 첫 센터다.
     * $profile 은 가입 때 생긴 빈 프로필에 넣을 값이다 (career_started_year, specialties, introduction, one_line_introduction)
     */
    protected function createTrainer(string $name, array $statuses, array $profile = []): Trainer
    {
        $trainer = Trainer::factory()->create(['name' => $name, 'center_id' => array_key_first($statuses)]);

        foreach ($statuses as $centerId => $status) {
            CenterTrainer::factory()->create(['center_id' => $centerId, 'trainer_id' => $trainer->id, 'status' => $status]);
        }

        if ($profile !== []) {
            $trainer->trainerProfile->update($profile);
        }

        return $trainer;
    }

    // 그 센터 가능시간. 이번 주 그 요일부터 8주 동안 매주 열린다 (시더처럼 이미 등록해 둔 가능시간)
    protected function createWeeklyAvailability(Trainer $trainer, Center $center, string $day, string $startTime, string $endTime): Availability
    {
        return Availability::factory()->at($day, $startTime, $endTime)->create([
            'trainer_id' => $trainer->id,
            'center_id' => $center->id,
            'started_on' => Weekday::getDateInWeek($day, today())->toDateString(),
            'ended_on' => today()->addWeeks(8)->toDateString(),
        ]);
    }

    // 그 회원이 그 트레이너의 완료 수업마다 쓴 리뷰 $count 개. 회차는 1 부터다
    protected function createReviews(Trainer $trainer, CenterUser $centerUser, int $count, array $attributes = []): Collection
    {
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'lesson_count' => max(10, $count)]);

        return collect(range(1, $count))->map(function (int $round) use ($ptTicket, $attributes) {
            $lesson = Lesson::factory()->for($ptTicket)->completed()->create(['round' => $round]);

            return Review::factory()->create(['lesson_id' => $lesson->id, ...$attributes]);
        });
    }

    protected function createReview(Trainer $trainer, CenterUser $centerUser, array $attributes = []): Review
    {
        return $this->createReviews($trainer, $centerUser, 1, $attributes)->first();
    }

    // 그 회원이 그 트레이너의 완료 수업 $count 개에 남긴 수업 만족도 응답 (LessonSatisfaction). 회차는 1 부터다
    protected function createSatisfactions(Trainer $trainer, CenterUser $centerUser, int $count, string $satisfaction): Collection
    {
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id, 'lesson_count' => max(10, $count)]);

        return collect(range(1, $count))->map(fn (int $round) => Lesson::factory()->for($ptTicket)->completed()->create([
            'round' => $round,
            'satisfaction' => $satisfaction,
            'satisfaction_responded_at' => now()->format('Y-m-d H:i:s'),
        ]));
    }

    // 그 센터 명부 행 (앱 계정과 이어진 회원)
    protected function createCenterUser(int $centerId, string $name): CenterUser
    {
        return CenterUser::factory()->create([
            'center_id' => $centerId,
            'user_id' => User::factory()->create(['name' => $name, 'center_id' => $centerId])->id,
        ]);
    }
}
