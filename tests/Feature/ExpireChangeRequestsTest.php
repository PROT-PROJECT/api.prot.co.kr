<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Notification;
use App\Models\PtTicket;
use App\Models\Trainer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\BaseTestCase;

class ExpireChangeRequestsTest extends BaseTestCase
{
    public function test_ends_only_requests_past_thirty_minutes_before_the_earlier_lesson(): void
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create();
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $this->user->id]);
        $ticket = PtTicket::factory()->create(['center_id' => $center->id, 'center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);

        // 바꿀 시각이 30분 안 / 원래 수업이 30분 안 / 아직 시간이 남음
        $requestedSoon = $this->request($ticket, '2026-05-15 10:00:00', '2026-05-13 10:20:00');
        $originalSoon = $this->request($ticket, '2026-05-13 10:30:00', '2026-05-16 10:00:00');
        $waiting = $this->request($ticket, '2026-05-17 10:00:00', '2026-05-18 10:00:00');

        $this->artisan('pt-bookings:expire-change-requests')->assertSuccessful();

        $status = fn (int $id) => DB::table('lesson_requests')->where('id', $id)->value('status');
        $this->assertSame('EXPIRED', $status($requestedSoon));
        $this->assertSame('EXPIRED', $status($originalSoon));
        $this->assertSame('PENDING', $status($waiting));
        $this->assertSame(2, Notification::query()->where('type', NotificationType::LESSON_REQUEST_ANSWERED)->count());
    }

    private function request(PtTicket $ticket, string $startedAt, string $requestedAt): int
    {
        $lesson = Lesson::factory()->for($ticket)->create([
            'scheduled_started_at' => $startedAt,
            'scheduled_ended_at' => Carbon::parse($startedAt)->addHour(),
        ]);

        return DB::table('lesson_requests')->insertGetId([
            'center_id' => $lesson->center_id,
            'type' => 'RESCHEDULE',
            'lesson_id' => $lesson->id,
            'center_user_id' => $lesson->center_user_id,
            'trainer_id' => $lesson->trainer_id,
            'requested_started_at' => $requestedAt,
            'status' => 'PENDING',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
