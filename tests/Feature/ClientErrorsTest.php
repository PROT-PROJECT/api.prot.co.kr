<?php

namespace Tests\Feature;

use App\Models\ClientError;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

class ClientErrorsTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면_오류_기록은_3개월이_지나면_지운다()
    {
        $this->json('post', '/api/client-errors', ['message' => '지울 기록', 'url' => '/home'])->assertStatus(200);
        $expired = ClientError::query()->where('message', '지울 기록')->sole();

        $this->travel(2)->months();
        $this->json('post', '/api/client-errors', ['message' => '남길 기록', 'url' => '/home'])->assertStatus(200);
        $kept = ClientError::query()->where('message', '남길 기록')->sole();

        $this->travel(32)->days();
        $this->artisan('model:prune', ['--model' => [ClientError::class]])->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelExists($kept);

        $prune = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'model:prune') && Str::contains($event->command, 'ClientError'));
        $this->assertEquals('10 4 * * *', $prune->expression);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면_오류_기록은_말일에_지울_때도_3개월이_지나기_전에는_남긴다()
    {
        // 5월 31일의 3개월 전은 2월 28일이다. 없는 날짜(2월 31일)를 3월로 넘기면 3월 1일 기록이 먼저 지워진다
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        $this->json('post', '/api/client-errors', ['message' => '남길 기록', 'url' => '/home'])->assertStatus(200);

        $this->travelTo(Carbon::parse('2027-05-31 04:10:00'));
        $this->artisan('model:prune', ['--model' => [ClientError::class]])->assertSuccessful();

        $this->assertEquals(1, ClientError::query()->count());
    }
}
