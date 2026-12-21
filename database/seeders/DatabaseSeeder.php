<?php

namespace Database\Seeders;

use App\Utils\Environment;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(RealSeeder::class);

        if (!Environment::isProd()) {
            $this->call(TestSeeder::class);
        }
    }
}
