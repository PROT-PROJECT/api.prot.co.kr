<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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
}
