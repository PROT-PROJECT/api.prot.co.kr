<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\Conversation;
use App\Models\Owner;
use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;

/*
 * 직접 탈퇴한 대표의 개인정보 삭제 (accounts:erase-withdrawn). 회원, 트레이너와 같은 7일 뒤에 지우고 센터와 거래 기록은 남긴다
 */
class OwnerWithdrawalErasureTest extends BaseTestCase
{
    private function owner(array $attributes = []): Owner
    {
        return Owner::factory()->create($attributes);
    }

    // 탈퇴한 지 $daysAgo 일이 된 계정. $self 가 false 면 관리자가 지운 것이다
    private function withdraw(Owner $owner, int $daysAgo, bool $self = true): void
    {
        DB::table('owners')->where('id', $owner->id)->update([
            'deleted_at' => now()->subDays($daysAgo),
            'withdrawn_at' => $self ? now()->subDays($daysAgo) : null,
        ]);
    }

    private function find(Owner $owner): object
    {
        return DB::table('owners')->where('id', $owner->id)->first();
    }

    private function ownerMessage(Owner $owner, Center $center, bool $isReported): int
    {
        $conversationId = DB::table('conversations')->insertGetId(['center_id' => $center->id, 'type' => 'OWNER_USER', 'created_at' => now(), 'updated_at' => now()]);
        $messageId = DB::table('messages')->insertGetId(['conversation_id' => $conversationId, 'sender_type' => 'owner', 'sender_id' => $owner->id, 'type' => 'TEXT', 'body' => '안녕하세요', 'created_at' => now(), 'updated_at' => now()]);
        if ($isReported) {
            DB::table('conversation_reports')->insert(['conversation_id' => $conversationId, 'reason' => 'ABUSE', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $messageId;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 직접_탈퇴하고_7일이_지난_대표의_개인정보를_지우고_센터는_남긴다()
    {
        $owner = $this->owner();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        DB::table('owner_support_inquiries')->insert(['owner_id' => $owner->id, 'center_id' => $center->id, 'type' => 'ETC', 'title' => '문의', 'content' => '내용', 'created_at' => now(), 'updated_at' => now()]);
        $message = $this->ownerMessage($owner, $center, false);
        $this->withdraw($owner, 7);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $erased = $this->find($owner);
        $this->assertSame('알 수 없음', $erased->name);
        $this->assertNull($erased->contact);
        $this->assertNull($erased->email);
        $this->assertSame('', $erased->password);
        $this->assertNotNull($erased->personal_info_erased_at);
        $this->assertDatabaseMissing('owner_support_inquiries', ['owner_id' => $owner->id]);
        $this->assertDatabaseMissing('messages', ['id' => $message]);
        $this->assertDatabaseHas('centers', ['id' => $center->id, 'owner_id' => $owner->id, 'deleted_at' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_지운_대표와_복구_기간_안의_대표는_지우지_않는다()
    {
        $deletedByAdmin = $this->owner();
        $this->withdraw($deletedByAdmin, 30, false);
        $recent = $this->owner();
        $this->withdraw($recent, 3);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        foreach ([$deletedByAdmin, $recent] as $owner) {
            $this->assertSame($owner->name, $this->find($owner)->name);
            $this->assertNull($this->find($owner)->personal_info_erased_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처리하지_않은_신고가_있으면_연락처와_메시지를_남긴다()
    {
        $owner = $this->owner();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $message = $this->ownerMessage($owner, $center, true);
        $this->withdraw($owner, 8);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $kept = $this->find($owner);
        $this->assertSame('알 수 없음', $kept->name);
        $this->assertNotNull($kept->contact);
        $this->assertNull($kept->personal_info_erased_at);
        $this->assertDatabaseHas('messages', ['id' => $message]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지울_대상을_고른_뒤_접수된_신고의_메시지와_연락처는_남긴다()
    {
        $owner = $this->owner();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $message = $this->ownerMessage($owner, $center, false);
        $this->withdraw($owner, 8);
        // 삭제가 그 대화를 잠그는 순간 신고가 접수된다
        Conversation::retrieved(function (Conversation $conversation) {
            DB::table('conversation_reports')->insert(['conversation_id' => $conversation->id, 'reason' => 'ABUSE', 'created_at' => now(), 'updated_at' => now()]);
        });

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertDatabaseHas('messages', ['id' => $message]);
        $this->assertNotNull($this->find($owner)->contact);
        $this->assertNull($this->find($owner)->personal_info_erased_at);
    }
}
