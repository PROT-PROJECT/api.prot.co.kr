<?php

namespace Tests\Feature;

use App\Models\ClientError;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use App\Providers\RouteServiceProvider;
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

    #[\PHPUnit\Framework\Attributes\Test]
    public function 긴_오류는_앞부분만_남기고_글이_아닌_값은_받지_않는다()
    {
        $this->json('post', '/api/client-errors', ['message' => str_repeat('가', 300), 'url' => '/' . str_repeat('a', 300)])->assertStatus(200);

        $clientError = ClientError::query()->sole();
        $this->assertEquals([255, 255], [mb_strlen($clientError->message), mb_strlen($clientError->url)]);

        $this->json('post', '/api/client-errors', ['message' => ['배열'], 'url' => '/home'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_정해진_횟수까지만_오류를_보낼_수_있다()
    {
        for ($i = 0; $i < RouteServiceProvider::CLIENT_ERROR_REQUESTS_PER_MINUTE; $i++) {
            $this->json('post', '/api/client-errors', ['message' => '오류', 'url' => '/home'])->assertStatus(200);
        }

        $this->json('post', '/api/client-errors', ['message' => '오류', 'url' => '/home'])->assertStatus(403);
    }
}
