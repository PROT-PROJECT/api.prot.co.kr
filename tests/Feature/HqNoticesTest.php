<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Owner;
use App\Models\Center;
use App\Models\User;
use Tests\BaseTestCase;

class HqNoticesTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_올린_본사_공지는_대표에게_알림이_가고_대표만_본다()
    {
        $boss = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $boss->id]);
        $boss->update(['center_id' => $center->id]);
        $admin = Admin::factory()->create();

        $id = $this->actingAs($admin, 'admin')->json('post', '/api/admin/hq-notices', ['title' => '점검 안내', 'body' => str_repeat('가', 600)])
            ->assertStatus(200)->json('data.id');

        $this->actingAs($boss, 'owner')->json('get', '/api/owner/hq-notices')->assertStatus(200)->assertJsonPath('data.0.title', '점검 안내');
        $this->json('get', '/api/owner/notifications')->assertStatus(200)
            ->assertJsonPath('data.0.type', 'OWNER_HQ_NOTICE')
            ->assertJsonPath('data.0.url', '/owner/notices')
            ->assertJsonPath('data.0.center_id', null)
            ->assertJsonPath('data.0.message', str_repeat('가', 497) . '...');

        $this->actingAs(User::factory()->create())->json('get', '/api/owner/hq-notices')->assertStatus(401);
        $this->actingAs($admin, 'admin')->json('delete', "/api/admin/hq-notices/{$id}")->assertStatus(200);
        $this->actingAs($boss, 'owner')->json('get', '/api/owner/hq-notices')->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 제목과_내용이_없으면_올릴_수_없다()
    {
        $this->actingAs(Admin::factory()->create(), 'admin')->json('post', '/api/admin/hq-notices', [])
            ->assertStatus(422)->assertJsonValidationErrors(['title', 'body']);
    }
}
