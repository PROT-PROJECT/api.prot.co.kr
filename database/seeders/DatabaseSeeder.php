<?php

namespace Database\Seeders;

use App\Utils\Environment;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * 시딩 진입점.
     */
    public function run(): void
    {
        // 모든 환경(실서버 포함)에서 필요한 기본 데이터
        $this->call(RealSeeder::class);

        // 운영 환경이 아니면 테스트용 더미 데이터도 함께 시딩
        if (!Environment::isProd()) {
            $this->call(TestSeeder::class);
        }
    }
}
