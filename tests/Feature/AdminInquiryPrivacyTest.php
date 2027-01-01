<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\CenterUser;
use App\Models\Inquiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminInquiryPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_is_hidden_until_the_assignee_opens_the_original(): void
    {
        $admin = Admin::factory()->create();
        $inquiry = Inquiry::factory()->create([
            'center_user_id' => CenterUser::factory()->create()->id,
            'title' => '기구 소음',
            'description' => '벨트에서 소음이 나요',
            'assigned_admin_id' => null,
        ]);
        $url = "/api/admin/inquiries/{$inquiry->id}";
        $base = ['type' => $inquiry->type, 'title' => $inquiry->title];
        $this->actingAs($admin, 'admin');

        $this->json('get', $url)->assertStatus(200)->assertJsonPath('data.title', '')->assertJsonPath('data.description', null)->assertJsonPath('data.photo_imgs', [])->assertJsonPath('data.photo_count', 0);
        $this->assertCount(0, $this->json('get', '/api/admin/inquiries', ['word' => '벨트'])->json('data'));
        $this->assertCount(0, $this->json('get', '/api/admin/inquiries', ['word' => '소음'])->json('data'));
        $this->assertCount(1, $this->json('get', '/api/admin/inquiries', ['word' => "Q-{$inquiry->id}"])->json('data'));
        $this->json('patch', $url, ['type' => $inquiry->type])->assertStatus(200);
        $this->assertSame('기구 소음', $inquiry->fresh()->title);

        $this->json('patch', $url, [...$base, 'answer' => '확인'])->assertStatus(403);
        $this->json('patch', $url, ['type' => $inquiry->type, 'title' => '다른 제목'])->assertStatus(403);
        $this->assertSame('기구 소음', $inquiry->fresh()->title);
        $this->assertSame('벨트에서 소음이 나요', $inquiry->fresh()->description);
        $this->assertNull($inquiry->fresh()->answered_at);

        $inquiry->update(['assigned_admin_id' => $admin->id]);
        $this->json('post', "{$url}/original", ['purpose' => 'INQUIRY_REPLY', 'reason' => '답변 작성'])->assertStatus(200)->assertJsonPath('data.title', '기구 소음')->assertJsonPath('data.description', '벨트에서 소음이 나요');
        $this->json('patch', $url, [...$base, 'answer' => '확인'])->assertStatus(200)->assertJsonPath('data.answer', null);
        $this->assertSame('확인', $inquiry->fresh()->answer);
        $this->assertNotNull($inquiry->fresh()->answered_at);
    }
}
