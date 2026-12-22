<?php

namespace Tests\Feature;

use App\Services\JwtBlacklistStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * JWT 블랙리스트 저장소 (DB). 로그아웃한 토큰이 무효가 되는 흐름은 UsersTest 에 있고, 여기서는 저장소 자체를 본다.
 */
class JwtBlacklistStorageTest extends TestCase
{
    use RefreshDatabase;

    private JwtBlacklistStorage $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = new JwtBlacklistStorage();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 넣은_항목을_다시_읽을_수_있다()
    {
        $this->storage->add('abc', ['valid_until' => 1800000000], 60);

        $this->assertSame(['valid_until' => 1800000000], $this->storage->get('abc'));
        $this->assertNull($this->storage->get('none'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_토큰을_다시_넣으면_덮어쓴다()
    {
        $this->storage->add('abc', ['valid_until' => 1], 60);
        $this->storage->add('abc', ['valid_until' => 2], 60);

        $this->assertSame(['valid_until' => 2], $this->storage->get('abc'));
        $this->assertSame(1, DB::table('jwt_blacklists')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 영원히_무효인_항목은_forever_로_읽힌다()
    {
        $this->storage->forever('abc', 'forever');

        $this->assertSame('forever', $this->storage->get('abc'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정리_시각이_지난_항목은_읽히지_않고_정리하면_지워진다()
    {
        $this->storage->add('old', ['valid_until' => 1], 60);
        $this->storage->add('new', ['valid_until' => 2], 60);
        DB::table('jwt_blacklists')->where('jti', 'old')->update(['expires_at' => now()->subMinute()]);

        $this->assertNull($this->storage->get('old'));
        $this->assertSame(1, JwtBlacklistStorage::prune());
        $this->assertSame(['valid_until' => 2], $this->storage->get('new'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지우면_읽히지_않는다()
    {
        $this->storage->add('abc', ['valid_until' => 1], 60);

        $this->assertTrue($this->storage->destroy('abc'));
        $this->assertNull($this->storage->get('abc'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비워도_블랙리스트_밖의_캐시는_남는다()
    {
        Cache::put('other', 'keep', 60);
        $this->storage->add('abc', ['valid_until' => 1], 60);

        $this->storage->flush();

        $this->assertNull($this->storage->get('abc'));
        $this->assertSame('keep', Cache::get('other'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 저장소를_바꾸기_전에_캐시에_들어간_로그아웃_토큰도_무효로_읽힌다()
    {
        Cache::put('legacy', ['valid_until' => 1700000000], 60);

        $this->assertSame(['valid_until' => 1700000000], $this->storage->get('legacy'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기본_저장소가_이_저장소로_바뀌어_있다()
    {
        $this->assertSame(JwtBlacklistStorage::class, config('jwt.providers.storage'));
    }
}
