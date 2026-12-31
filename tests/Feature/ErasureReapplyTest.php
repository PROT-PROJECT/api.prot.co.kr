<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\BaseTestCase;

/*
 * 백업 복원 뒤 다시 삭제. 지운 계정 번호를 DB 밖에 남기고, 되살아난 계정만 손으로 다시 지운다
 */
class ErasureReapplyTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 지운_계정은_목록에_남고_복원된_계정은_apply_로만_다시_지운다()
    {
        Storage::fake('erasures');
        $user = User::factory()->create(['name' => '박회원', 'contact' => '01012341234']);
        $user->delete();
        $user->forceFill(['deleted_at' => now()->subDays(8)])->saveQuietly();
        $this->artisan('accounts:erase-withdrawn')->assertSuccessful();
        Storage::disk('erasures')->assertExists("user/{$user->id}_{$user->created_at->getTimestamp()}.json");
        $this->assertStringNotContainsString('01012341234', Storage::disk('erasures')->get("user/{$user->id}_{$user->created_at->getTimestamp()}.json"));

        // 탈퇴하기 전 백업으로 되돌린 것처럼 값을 되살린다
        $restore = fn () => User::withTrashed()->whereKey($user->id)->update(['name' => '박회원', 'contact' => '01012341234', 'deleted_at' => null, 'personal_info_erased_at' => null]);
        $restore();

        $this->artisan('accounts:reapply-erasures')->assertSuccessful();
        $this->assertSame('박회원', User::query()->findOrFail($user->id)->name);

        $this->artisan('accounts:reapply-erasures', ['--apply' => true])->assertSuccessful();
        $erased = User::withTrashed()->findOrFail($user->id);
        $this->assertSame(['알 수 없음', null], [$erased->name, $erased->contact]);
        $this->assertTrue($erased->isPersonalInfoErased());

        // 번호는 같지만 만든 시각이 다른 계정은 건드리지 않는다
        $restore();
        User::query()->whereKey($user->id)->update(['created_at' => now()->addDay()]);
        $this->artisan('accounts:reapply-erasures', ['--apply' => true])->assertSuccessful();
        $this->assertSame('박회원', User::query()->findOrFail($user->id)->name);

        // --record 는 DB 의 지운 계정을 목록에 채운다
        Storage::disk('erasures')->delete("user/{$user->id}_{$user->created_at->getTimestamp()}.json");
        User::query()->whereKey($user->id)->update(['deleted_at' => now()->subDays(8), 'personal_info_erased_at' => now()]);
        $this->artisan('accounts:reapply-erasures', ['--record' => true])->assertSuccessful();
        Storage::disk('erasures')->assertExists("user/{$user->id}_" . User::withTrashed()->findOrFail($user->id)->created_at->getTimestamp() . '.json');
    }
}
