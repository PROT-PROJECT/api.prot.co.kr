<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Tests\BaseTestCase;

class CloseOpenCheckInsTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-14 20:00:00'));
    }

    private function createCheckIn(string $checkedInAt, ?string $checkedOutAt = null): CheckIn
    {
        return CheckIn::factory()->at(Carbon::parse($checkedInAt), $checkedOutAt === null ? null : Carbon::parse($checkedOutAt))->create();
    }

    private function closeOpenCheckIns(): void
    {
        $this->artisan('check-ins:close-open')->assertExitCode(0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 입장_후_6시간이_지난_출석은_입장_6시간_뒤로_퇴장한다()
    {
        $checkIn = $this->createCheckIn('2026-05-14 13:00:00');

        $this->closeOpenCheckIns();

        $checkIn->refresh();
        $this->assertEquals('2026-05-14 19:00:00', $checkIn->checked_out_at);
        $this->assertEquals(1, $checkIn->is_auto_checked_out);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 입장_후_정확히_6시간인_출석도_퇴장한다()
    {
        $checkIn = $this->createCheckIn('2026-05-14 14:00:00');

        $this->closeOpenCheckIns();

        $this->assertEquals('2026-05-14 20:00:00', $checkIn->fresh()->checked_out_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 입장_후_6시간이_안_된_출석은_그대로_둔다()
    {
        $checkIn = $this->createCheckIn('2026-05-14 14:01:00');

        $this->closeOpenCheckIns();

        $this->assertNull($checkIn->fresh()->checked_out_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_퇴장한_출석은_바꾸지_않는다()
    {
        $checkIn = $this->createCheckIn('2026-05-14 10:00:00', '2026-05-14 11:30:00');

        $this->closeOpenCheckIns();

        $checkIn->refresh();
        $this->assertEquals('2026-05-14 11:30:00', $checkIn->checked_out_at);
        $this->assertEquals(0, $checkIn->is_auto_checked_out);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지난_날_퇴장_없이_남은_출석은_다음_날로_넘어가도_6시간_뒤로_채운다()
    {
        $checkIn = $this->createCheckIn('2026-05-10 19:42:00');

        $this->closeOpenCheckIns();

        $this->assertEquals('2026-05-11 01:42:00', $checkIn->fresh()->checked_out_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 퇴장_전_출석이_1000건을_넘어도_한_번에_모두_퇴장한다()
    {
        $firstCheckIn = $this->createCheckIn('2026-05-13 19:00:00');
        collect(range(1, 1000))
            ->map(function (int $daysAgo) use ($firstCheckIn) {
                $checkedInAt = Carbon::parse($firstCheckIn->checked_in_at)->subDays($daysAgo);

                return array_merge(Arr::except($firstCheckIn->getAttributes(), ['id']), [
                    'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
                    'checked_in_on' => $checkedInAt->format('Y-m-d'),
                ]);
            })
            ->chunk(100)
            ->each(fn ($rows) => CheckIn::query()->insert($rows->values()->all()));

        $this->closeOpenCheckIns();

        $this->assertEquals(1001, CheckIn::query()->count());
        $this->assertEquals(0, CheckIn::query()->whereNull('checked_out_at')->count());
    }
}
