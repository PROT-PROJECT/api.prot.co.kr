<?php

namespace Database\Factories;

use App\Models\Center;
use App\Models\CenterTossKey;
use Illuminate\Support\Str;

class CenterTossKeyFactory extends BaseFactory
{
    protected $model = CenterTossKey::class;

    // 대표가 등록하는 주문서형, 결제창형 연동 라이브 키 모양의 값이다. 실제 키가 아니다 (테스트는 토스 API 를 Http::fake 로 바꾼다)
    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'client_key' => CenterTossKey::CLIENT_KEY_PREFIX . Str::random(24),
            'secret_key' => CenterTossKey::SECRET_KEY_PREFIX . Str::random(24),
        ];
    }
}
