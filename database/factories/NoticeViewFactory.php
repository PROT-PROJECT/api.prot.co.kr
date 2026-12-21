<?php

namespace Database\Factories;

use App\Models\Notice;
use App\Models\NoticeView;
use App\Models\User;

class NoticeViewFactory extends BaseFactory
{
    protected $model = NoticeView::class;

    public function definition(): array
    {
        return [
            'notice_id' => Notice::factory(),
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
