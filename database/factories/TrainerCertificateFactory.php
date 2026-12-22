<?php

namespace Database\Factories;

use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;

// 기본은 인증 전 자격증이다
class TrainerCertificateFactory extends BaseFactory
{
    protected $model = TrainerCertificate::class;

    private const CERTIFICATES = [
        ['생활스포츠지도사 2급', '문화체육관광부'],
        ['NSCA-CSCS', 'NSCA'],
        ['NASM-CPT', 'NASM'],
        ['건강운동관리사', '국민체육진흥공단'],
    ];

    public function definition(): array
    {
        [$name, $issuer] = $this->faker->randomElement(self::CERTIFICATES);

        return [
            'trainer_profile_id' => TrainerProfile::factory(),
            'name' => $name,
            'issuer' => $issuer,
            'acquired_year' => $this->faker->numberBetween(now()->year - 10, now()->year),
            'verified_at' => null,
        ];
    }

    // 관리자가 인증한 자격증 (프로필 배지)
    public function verified(): static
    {
        return $this->state(fn () => ['verified_at' => now()->subDay()->format('Y-m-d H:i:s')]);
    }
}
