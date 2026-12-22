<?php

namespace Database\Factories;

use App\Enums\NoticeAudience;
use App\Enums\NoticeType;
use App\Models\Center;
use App\Models\Notice;
use Carbon\Carbon;

/*
 * 기본은 어제 게시한 전체 회원 공지다 (게시중, 기간 없음, 배너와 푸시 꺼짐). 작성자는 센터 대표다.
 * 제목은 검색어 테스트가 다른 글을 잘못 고르지 않게 하나로 둔다
 */
class NoticeFactory extends BaseFactory
{
    protected $model = Notice::class;

    public function definition(): array
    {
        return [
            'center_id' => Center::factory(),
            'owner_id' => fn (array $attributes) => Center::withTrashed()->find($attributes['center_id'])->owner_id,
            'type' => NoticeType::NOTICE,
            'title' => '락커룸 정기 청소 일정',
            'description' => '<p>안녕하세요, 스트롱핏 강남점입니다.</p><p>이용에 참고 부탁드립니다.</p>',
            'published_at' => now()->subDay()->format('Y-m-d H:i:s'),
            'started_on' => null,
            'ended_on' => null,
            'is_banner' => 0,
            'is_push' => 0,
            'pushed_at' => null,
            'audiences' => [NoticeAudience::ALL],
        ];
    }

    public function event(): static
    {
        return $this->state(['type' => NoticeType::EVENT]);
    }

    // 임시저장 (게시 시각 없음)
    public function draft(): static
    {
        return $this->state(['published_at' => null]);
    }

    // 그 시각에 발행할 예약 글
    public function scheduledAt(Carbon $publishedAt): static
    {
        return $this->state(['published_at' => $publishedAt->format('Y-m-d H:i:s')]);
    }

    // 기간 끝이 어제라 종료된 글
    public function ended(): static
    {
        return $this->state(['ended_on' => today()->subDay()->toDateString()]);
    }

    public function banner(): static
    {
        return $this->state(['is_banner' => 1]);
    }

    public function audiences(array $audiences): static
    {
        return $this->state(['audiences' => $audiences]);
    }
}
