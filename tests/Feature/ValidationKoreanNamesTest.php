<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\Owner;
use Tests\BaseTestCase;

// 검증 문구에 영어 필드명(lesson confirm hours 등)이 아니라 화면 라벨과 같은 한국어 이름이 나온다
class ValidationKoreanNamesTest extends BaseTestCase
{
    private Owner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $center->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 검증_실패_문구는_화면_라벨과_같은_한국어_필드명을_쓴다()
    {
        $cases = [
            ['patch', '/api/owner/center/booking-cancel-policy', ['booking_cancel_policy' => 'PREVIOUS_DAY', 'lesson_confirm_hours' => 'x', 'effective_on' => 'x'], ['수업 확인 기한은 정수여야 합니다', '시행일은']],
            ['post', '/api/owner/membership-pauses', ['center_user_id' => 1, 'started_on' => 'x', 'ended_on' => 'x'], ['휴회 시작일은', '휴회 종료일은']],
            ['delete', '/api/owner/center-exercises', [], ['운동을 입력해주세요']],
            ['post', '/api/owner/conversations', [], ['회원을 입력해주세요']],
            ['post', '/api/owner/pt-products', ['lesson_count' => 0, 'lesson_minutes' => 0], ['레슨 횟수는 최소 1 이상이어야 합니다']],
        ];

        foreach ($cases as [$method, $url, $data, $phrases]) {
            $text = json_encode($this->actingAs($this->owner)->json($method, $url, $data)->assertStatus(422)->json(), JSON_UNESCAPED_UNICODE);
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text, "$method $url");
            }
            $this->assertDoesNotMatchRegularExpression('/[a-z]+ [a-z]+(은|는|이|가|을|를) /', $text, "$method $url 에 영어 필드명이 남았다");
        }
    }
}
