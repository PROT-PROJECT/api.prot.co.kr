<?php

namespace Database\Factories;

use App\Models\Notice;
use App\Models\NoticeView;
use App\Models\User;

// 기본은 회원이 오늘 본 기록이다
class NoticeViewFactory extends BaseFactory
{
    protected $model = NoticeView::class;

    public function definition(): array
    {
        return [
            'notice_id' => Notice::factory(),
            // 본 계정은 ->for($account, 'account') 로 바꾼다 (트레이너 Trainer)
            'account_type' => (new User())->getMorphClass(),
            'account_id' => User::factory(),
            'viewed_on' => today()->toDateString(),
        ];
    }

    public function viewedOn(string $date): static
    {
        return $this->state(['viewed_on' => $date]);
    }
}
