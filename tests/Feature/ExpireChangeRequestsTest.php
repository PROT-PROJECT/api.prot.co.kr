<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Notification;
use App\Models\PtBooking;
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

    public function test_tells_member_and_trainer_once_and_stays_quiet_for_closed_lessons(): void
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $center = Center::factory()->create();
        $trainer = Trainer::factory()->create();
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $this->user->id]);
        $ticket = PtTicket::factory()->create(['center_id' => $center->id, 'center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $booking = PtBooking::factory()->accepted()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);

        $linked = $this->request($ticket, '2026-05-15 10:00:00', '2026-05-13 10:20:00', $booking->id);
        $canceled = $this->request($ticket, '2026-05-13 10:20:00', '2026-05-16 10:00:00', $booking->id, 'CANCELED');
        $started = $this->request($ticket, '2026-05-13 09:30:00', '2026-05-17 10:00:00', $booking->id, 'IN_PROGRESS');

        $this->artisan('pt-bookings:expire-change-requests')->assertSuccessful();
        $this->artisan('pt-bookings:expire-change-requests')->assertSuccessful();

        $status = fn (int $id) => DB::table('lesson_requests')->where('id', $id)->value('status');
        $this->assertSame(['EXPIRED', 'CANCELED', 'EXPIRED'], [$status($linked), $status($canceled), $status($started)]);
        $count = fn (string $type) => Notification::query()->where('type', $type)->count();
        $this->assertSame([1, 1], [$count(NotificationType::LESSON_REQUEST_ANSWERED), $count(NotificationType::PT_BOOKING_RESCHEDULED)]);
    }

    private function request(PtTicket $ticket, string $startedAt, string $requestedAt, ?int $bookingId = null, string $lessonStatus = 'SCHEDULED'): int
    {
        $lesson = Lesson::factory()->for($ticket)->create([
            'scheduled_started_at' => $startedAt,
            'scheduled_ended_at' => Carbon::parse($startedAt)->addHour(),
        ]);
        DB::table('lessons')->where('id', $lesson->id)->update(['status' => $lessonStatus]);

        return DB::table('lesson_requests')->insertGetId([
            'center_id' => $lesson->center_id,
            'pt_booking_id' => $bookingId,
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
