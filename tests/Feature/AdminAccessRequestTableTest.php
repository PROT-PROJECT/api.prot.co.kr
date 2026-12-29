<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\BaseTestCase;

class AdminAccessRequestTableTest extends BaseTestCase
{
    #[Test]
    public function 같은_대상에_대기_중인_원문_열람_신청은_하나만_들어간다()
    {
        $adminId = Admin::factory()->create()->id;
        $insert = fn (string $status) => DB::table('admin_access_requests')->insert([
            'admin_id' => $adminId, 'target_type' => 'inquiry', 'target_id' => 1, 'reason' => '확인', 'scope' => '첨부', 'requested_until' => now(), 'status' => $status,
        ]);

        $insert('REJECTED');
        $insert('REJECTED');
        $insert('PENDING');

        $this->expectException(UniqueConstraintViolationException::class);
        $insert('PENDING');
    }

    #[Test]
    public function 열람_범위_칸은_비어_있어도_예전_모양_그대로_들어간다()
    {
        $this->assertTrue(Schema::hasColumns('admin_access_requests', ['items', 'message_from', 'message_until', 'approved_items', 'approved_message_from', 'approved_message_until', 'end_reason']));

        $adminId = Admin::factory()->create()->id;
        DB::table('admin_access_requests')->insert([
            'admin_id' => $adminId, 'target_type' => 'INQUIRY', 'target_id' => 1, 'reason' => '확인', 'scope' => '연락처, 사진', 'requested_until' => now(), 'status' => 'PENDING',
        ]);
        DB::table('admin_access_requests')->insert([
            'admin_id' => $adminId, 'target_type' => 'CONVERSATION', 'target_id' => 2, 'reason' => '확인', 'scope' => '구간', 'requested_until' => now(), 'status' => 'PENDING',
            'items' => null, 'message_from' => '2027-01-08 10:00:00', 'message_until' => '2027-01-08 10:59:59', 'approved_message_from' => '2027-01-08 10:10:00', 'end_reason' => 'ASSIGNEE_CHANGED',
        ]);
        DB::table('admin_access_requests')->insert([
            'admin_id' => $adminId, 'target_type' => 'INQUIRY', 'target_id' => 3, 'reason' => '확인', 'scope' => '연락처', 'requested_until' => now(), 'status' => 'APPROVED',
            'items' => json_encode(['CONTACT', 'PHOTOS']), 'approved_items' => json_encode(['CONTACT']),
        ]);

        $row = DB::table('admin_access_requests')->where('target_id', 3)->first();
        $this->assertSame(['CONTACT'], json_decode($row->approved_items, true));
        $this->assertNull(DB::table('admin_access_requests')->where('target_id', 1)->value('items'));
    }
}
