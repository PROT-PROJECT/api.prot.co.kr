<?php

namespace Database\Factories;

use App\Enums\Gender;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use Illuminate\Support\Collection;

/*
 * 트레이너 계정 (휴대폰으로 로그인해 비밀번호가 없다). 가입처럼 빈 프로필을 같이 만든다 (06, 트레이너마다 한 행).
 * TrainerProfileFactory 가 프로필 값을 채워 만들 때만 withoutProfile() 로 프로필 없이 만든다
 */
class TrainerFactory extends BaseFactory
{
    protected $model = Trainer::class;

    public function definition(): array
    {
        return [
            'name' => $this->faker->name(),
            'contact' => $this->fakePhoneNumber(),
            'gender' => $this->faker->randomElement(Gender::getValues()),
            'trainer_code' => Trainer::generateTrainerCode(),
            'terms_agreed_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Trainer $trainer) => TrainerProfile::query()->create(['trainer_id' => $trainer->id]));
    }

    // 프로필 없는 트레이너. configure 가 더한 프로필 만들기를 뺀다
    public function withoutProfile(): static
    {
        return $this->newInstance(['afterCreating' => new Collection()]);
    }

    // 며칠 전에 탈퇴한 계정 (7일 재가입 막기 확인)
    public function withdrawn(int $daysAgo = 1): static
    {
        return $this->state(fn () => [
            'deleted_at' => now()->subDays($daysAgo),
        ]);
    }
}
