<?php

namespace Database\Factories;

use App\Enums\TrainerSpecialty;
use App\Models\TrainerProfile;
use App\Models\Trainer;

/*
 * 경력, 전문분야, 소개를 채운 프로필. 트레이너 계정(Trainer::factory())은 빈 프로필을 같이 만들어서,
 * 이 팩토리는 프로필 없는 트레이너를 새로 만들어 붙인다. 있는 트레이너의 프로필 값을 바꿀 때는 그 트레이너의 trainerProfile 을 고친다
 */
class TrainerProfileFactory extends BaseFactory
{
    protected $model = TrainerProfile::class;

    private const ONE_LINE_INTRODUCTIONS = [
        '튼튼한 하체를 만들어드릴게요',
        '체형 교정부터 차근차근 함께해요',
        '바른 자세로 다치지 않는 운동을 알려드려요',
        '목표 체중까지 끝까지 함께 달려요',
    ];

    public function definition(): array
    {
        $careerYears = $this->faker->numberBetween(1, 12);

        return [
            'trainer_id' => Trainer::factory()->withoutProfile(),
            'career_started_year' => TrainerProfile::toCareerStartedYear($careerYears),
            'specialties' => $this->faker->randomElements(TrainerSpecialty::getValues(), $this->faker->numberBetween(1, 2)),
            'introduction' => "{$careerYears}년차 트레이너입니다. 회원님 몸 상태에 맞춘 1:1 프로그램으로 통증 없이 꾸준히 운동할 수 있게 도와드립니다.",
            'one_line_introduction' => $this->faker->randomElement(self::ONE_LINE_INTRODUCTIONS),
        ];
    }

    // 가입하고 아직 고치지 않은 프로필 (경력, 전문분야, 소개가 비었다)
    public function blank(): static
    {
        return $this->state([
            'career_started_year' => null,
            'specialties' => null,
            'introduction' => null,
            'one_line_introduction' => null,
        ]);
    }
}
