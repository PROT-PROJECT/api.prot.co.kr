<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Services\HolidaySync;
use Database\Seeders\RealSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use App\Enums\NotificationType;
use App\Models\Consultation;
use App\Models\Notification;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 02 센터와 소속: 공휴일 자동 등록 (holidays:sync). 공공데이터포털 한국천문연구원 특일 정보 API 에서 올해와 내년 공휴일을 받는다
 * 응답 모양은 2026-12-14 실제 응답을 따른다. 여러 건이면 item 이 배열, 1건이면 객체, 0건이면 items 가 빈 글자다
 */
class HolidaySyncTest extends BaseTestCase
{
    const SERVICE_KEY = 'test-service-key';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.nts.service_key' => self::SERVICE_KEY]);
        $this->travelTo('2026-12-14 04:30:00');
        Sleep::fake();
    }

    private function item(int $date, string $name, string $isHoliday = 'Y'): array
    {
        return ['dateKind' => '01', 'dateName' => $name, 'isHoliday' => $isHoliday, 'locdate' => $date, 'seq' => 1];
    }

    private function body(array $items): array
    {
        return [
            'response' => [
                'header' => ['resultCode' => '00', 'resultMsg' => 'NORMAL SERVICE.'],
                'body' => ['items' => $items === [] ? '' : ['item' => $items], 'numOfRows' => 100, 'pageNo' => 1],
            ],
        ];
    }

    // 연도별 응답 [연도 => item]. 적지 않은 연도는 0건으로 온다
    private function fakeHolidays(array $itemsByYear): void
    {
        Http::fake(fn (Request $request) => Http::response($this->body($itemsByYear[$request['solYear']] ?? [])));
    }

    private function savedHolidays(): array
    {
        return Holiday::query()->orderBy('date')->pluck('name', 'date')->all();
    }

    private function syncFailedMessage(): string
    {
        try {
            app(HolidaySync::class)->sync(2026);
        } catch (RuntimeException $exception) {
            // 로그에는 이어진 예외의 문구까지 남는다
            return $exception->getMessage() . $exception->getPrevious()?->getMessage();
        }

        $this->fail('공휴일을 받지 못하면 예외가 나야 합니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 올해와_내년_공휴일을_받아_등록한다()
    {
        $this->fakeHolidays([
            2026 => [$this->item(20260924, '추석'), $this->item(20261225, '기독탄신일')],
            2027 => [$this->item(20270101, '1월1일')],
        ]);

        $this->artisan('holidays:sync')->assertSuccessful();

        $this->assertSame(['2026-09-24' => '추석', '2026-12-25' => '기독탄신일', '2027-01-01' => '1월1일'], $this->savedHolidays());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => Str::startsWith($request->url(), HolidaySync::URL) && $request['serviceKey'] === self::SERVICE_KEY);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_등록된_날짜는_그대로_두고_특일_정보에_없는_날짜도_지우지_않는다()
    {
        Holiday::factory()->create(['date' => '2026-12-25', 'name' => '성탄절']);
        Holiday::factory()->create(['date' => '2026-12-28', 'name' => '임시공휴일']);
        $this->fakeHolidays([2026 => [$this->item(20260924, '추석'), $this->item(20261225, '기독탄신일')]]);

        $this->artisan('holidays:sync')->assertSuccessful();
        $this->artisan('holidays:sync')->assertSuccessful();

        $this->assertSame(['2026-09-24' => '추석', '2026-12-25' => '성탄절', '2026-12-28' => '임시공휴일'], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결과가_1건이라_객체로_와도_등록한다()
    {
        $this->fakeHolidays([2026 => $this->item(20261225, '기독탄신일')]);

        $this->artisan('holidays:sync')->assertSuccessful();

        $this->assertSame(['2026-12-25' => '기독탄신일'], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쉬지_않는_날은_등록하지_않는다()
    {
        $this->fakeHolidays([2026 => [$this->item(20260717, '제헌절', 'N'), $this->item(20260815, '광복절')]]);

        $this->artisan('holidays:sync')->assertSuccessful();

        $this->assertSame(['2026-08-15' => '광복절'], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름이_20자보다_길면_20자까지만_등록한다()
    {
        // 특일 정보의 명칭은 50자까지 올 수 있고 holidays.name 은 20자다. 그대로 넣으면 MySQL 이 거절해 뒤 공휴일까지 빠진다
        $this->fakeHolidays([2026 => [$this->item(20260603, '임시공휴일(제9회 전국동시지방선거 투표일)'), $this->item(20260606, '현충일')]]);

        $this->artisan('holidays:sync')->assertSuccessful();

        $this->assertSame(['2026-06-03' => '임시공휴일(제9회 전국동시지방선거 투', '2026-06-06' => '현충일'], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연결이_한_번_끊기면_다시_받아_등록한다()
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return $attempts === 1
                ? throw new ConnectionException('cURL error 35: unexpected eof while reading')
                : Http::response($this->body([$this->item(20261225, '기독탄신일')]));
        });

        app(HolidaySync::class)->sync(2026);

        $this->assertSame(['2026-12-25' => '기독탄신일'], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연결이_계속_끊기면_3번_보낸_뒤_서비스_키를_남기지_않고_실패한다()
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            // Guzzle 연결 실패 문구는 끝에 서비스 키가 든 요청 주소를 붙인다
            throw new ConnectionException("cURL error 35: unexpected eof while reading for {$request->url()}");
        });

        $message = $this->syncFailedMessage();

        $this->assertSame(3, $attempts);
        $this->assertStringContainsString('cURL error 35', $message);
        $this->assertStringNotContainsString(self::SERVICE_KEY, $message);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 정상_응답이_아니면_0건으로_넘기지_않고_실패한다()
    {
        $responses = [
            // 활용신청하지 않은 키 (2026-12-14 실제 응답)
            fn () => Http::response(['OpenAPI_ServiceResponse' => ['cmmMsgHeader' => ['errMsg' => 'SERVICE_KEY_IS_NOT_REGISTERED_ERROR', 'returnReasonCode' => '30']]], 403),
            fn () => Http::response('<OpenAPI_ServiceResponse><cmmMsgHeader><errMsg>SERVICE ERROR</errMsg></cmmMsgHeader></OpenAPI_ServiceResponse>'),
            fn () => Http::response(['response' => ['header' => ['resultCode' => '99', 'resultMsg' => 'UNKNOWN_ERROR']]]),
            fn (Request $request) => Http::response("Unauthorized request {$request->url()}", 401),
        ];
        Http::fake(function (Request $request) use (&$responses) {
            return array_shift($responses)($request);
        });

        for ($i = 0; $i < 4; $i++) {
            $message = $this->syncFailedMessage();
            $this->assertStringContainsString('공휴일을 받지 못했습니다.', $message);
            $this->assertStringNotContainsString(self::SERVICE_KEY, $message);
        }

        // 연결 실패가 아니면 다시 보내지 않는다
        Http::assertSentCount(4);
        $this->assertSame([], $this->savedHolidays());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 공휴일을_받은_뒤에_시더를_돌려도_같은_날짜에서_멈추지_않는다()
    {
        // 새 서버에서 스케줄러를 먼저 켜고 나중에 시드하는 경우
        $this->fakeHolidays([2026 => [$this->item(20261225, '기독탄신일')]]);
        $this->artisan('holidays:sync')->assertSuccessful();

        (new RealSeeder())->createHolidays();

        $this->assertSame(count(RealSeeder::HOLIDAYS), Holiday::query()->count());
        $this->assertSame('기독탄신일', Holiday::query()->where('date', '2026-12-25')->value('name'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 공휴일은_매일_새벽_4시_30분에_받는다()
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'holidays:sync'));

        $this->assertNotNull($event);
        $this->assertSame('30 4 * * *', $event->expression);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 새로_공휴일이_된_날의_상담_신청은_그대로_두고_대표에게_알린다()
    {
        $consultation = Consultation::factory()->visitingAt(Carbon::parse('2026-12-25 10:00:00'))->create();
        Consultation::factory()->visitingAt(Carbon::parse('2026-12-24 10:00:00'))->create();
        $this->fakeHolidays([2026 => [$this->item(20261225, '기독탄신일')]]);

        $this->artisan('holidays:sync')->assertSuccessful();
        $this->artisan('holidays:sync')->assertSuccessful();

        $notification = Notification::query()->sole();
        $this->assertEquals([NotificationType::OWNER_CONSULTATION_REQUESTED, $consultation->id], [$notification->type, $notification->subject_id]);
        $this->assertEquals($consultation->status, $consultation->fresh()->status);
    }
}
