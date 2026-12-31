<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Enums\NotificationCategory;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Jobs\SendNotification;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\Owner;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Services\Fcm;
use App\Services\Notifier;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\BaseTestCase;
use Tests\Models\NotifiableItem;

class NotificationsTest extends BaseTestCase
{
    private Center $gangnam;

    private Trainer $trainer;

    private Owner $owner;

    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        Relation::morphMap([NotifiableItem::MORPH_TYPE => NotifiableItem::class]);

        $this->owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);
    }

    private function createNotification(User|Trainer $account, string $type, array $attributes = []): Notification
    {
        return Notification::factory()->for($account, 'account')->create(['type' => $type, ...$attributes]);
    }

    private function createNotificationDaysAgo(User|Trainer $account, string $type, int $daysAgo): Notification
    {
        return Notification::factory()->daysAgo($daysAgo)->for($account, 'account')->create(['type' => $type]);
    }

    private function createLesson(array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        $ptTicket = PtTicket::factory()->create([
            'center_user_id' => ($centerUser ?? $this->centerUser)->id,
            'trainer_id' => ($trainer ?? $this->trainer)->id,
        ]);

        return Lesson::factory()->for($ptTicket)->create($attributes);
    }

    private function createLessonAt(Carbon $scheduledStartedAt, array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        return $this->createLesson([
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            ...$attributes,
        ], $centerUser, $trainer);
    }

    private function createPushToken(User|Trainer $account): PushToken
    {
        return PushToken::factory()->for($account, 'account')->create();
    }

    private function getListIds(string $uri, array $query = []): array
    {
        return collect($this->json('get', $uri, $query)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    private function getListUrls(string $uri): array
    {
        return collect($this->json('get', $uri)->assertStatus(200)->json('data'))->pluck('url')->all();
    }

    private function sendNotice(array $accounts, ?Model $notice = null): void
    {
        Notifier::send($accounts, NotificationType::NOTICE_PUBLISHED, '5월 휴무 안내 (어린이날)', '새 공지가 등록됐어요', $notice ?? NotifiableItem::withId(1));
    }

    private function sendLessonReminder(array $accounts): void
    {
        Notifier::send($accounts, NotificationType::LESSON_REMINDER, '김민수 트레이너', '오늘 19:00 PT 30분 전이에요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_알림_목록을_조회할_수_있다()
    {
        $older = $this->createNotificationDaysAgo($this->user, NotificationType::LESSON_REMINDER, 2);
        $newer = $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['created_at' => now()->subHour()]);
        $sameTime = $this->createNotification($this->user, NotificationType::EVENT_PUBLISHED, ['created_at' => now()->subHour()]);
        $this->createNotification($this->other, NotificationType::NOTICE_PUBLISHED);

        $this->assertEquals([$sameTime->id, $newer->id, $older->id], $this->getListIds('/api/notifications'));

        $response = $this->json('get', '/api/notifications', ['per_page' => 2])->assertStatus(200);
        $this->assertEquals([$sameTime->id, $newer->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals(3, $response->json('meta.total'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_분류별_알림_목록을_조회할_수_있다()
    {
        $lessonReminder = $this->createNotificationDaysAgo($this->user, NotificationType::LESSON_REMINDER, 1);
        $journalWritten = $this->createNotificationDaysAgo($this->user, NotificationType::JOURNAL_WRITTEN, 2);
        $notice = $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 3);
        $event = $this->createNotificationDaysAgo($this->user, NotificationType::EVENT_PUBLISHED, 4);
        $checkIn = $this->createNotificationDaysAgo($this->user, NotificationType::CHECK_IN, 5);

        $this->assertEquals([$lessonReminder->id, $journalWritten->id], $this->getListIds('/api/notifications', ['category' => NotificationCategory::PT]));
        $this->assertEquals([$notice->id], $this->getListIds('/api/notifications', ['category' => NotificationCategory::NOTICE]));
        $this->assertEquals([$event->id], $this->getListIds('/api/notifications', ['category' => NotificationCategory::EVENT]));
        $this->assertEquals(
            [$lessonReminder->id, $journalWritten->id, $notice->id, $event->id, $checkIn->id],
            $this->getListIds('/api/notifications')
        );

        $this->json('get', '/api/notifications', ['category' => 'MESSAGE'])->assertStatus(422)->assertJsonValidationErrors('category');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30일이_지난_알림을_목록에서_볼_수_없다()
    {
        $kept = $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 29);
        $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 31);

        $this->assertEquals(2, Notification::query()->count());
        $this->assertEquals([$kept->id], $this->getListIds('/api/notifications'));

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 1)
            ->assertJsonPath('data.category_counts.NOTICE', 1)
            ->assertJsonPath('data.unread_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_알림_분류별_개수를_조회할_수_있다()
    {
        $this->travelTo(today()->setTime(12, 0));

        $this->createNotification($this->user, NotificationType::LESSON_REMINDER, ['created_at' => now()->subMinutes(10)]);
        $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['created_at' => now()->subHour()]);
        Notification::factory()->daysAgo(1)->read()->for($this->user, 'account')->create(['type' => NotificationType::JOURNAL_WRITTEN]);
        Notification::factory()->daysAgo(20)->read()->for($this->user, 'account')->create(['type' => NotificationType::NOTICE_PUBLISHED]);
        Notification::factory()->daysAgo(31)->for($this->user, 'account')->create(['type' => NotificationType::NOTICE_PUBLISHED]);
        $this->createNotification($this->other, NotificationType::EVENT_PUBLISHED);

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 4)
            ->assertJsonPath('data.category_counts', [NotificationCategory::PT => 2, NotificationCategory::NOTICE => 2, NotificationCategory::EVENT => 0])
            ->assertJsonPath('data.today_unread_count', 2)
            ->assertJsonPath('data.unread_count', 2);

        $this->json('get', '/api/notifications/summary', ['category' => NotificationCategory::PT])
            ->assertStatus(200)
            ->assertJsonPath('data.today_unread_count', 1)
            ->assertJsonPath('data.total_count', 4);

        Notification::factory()->read()->for($this->user, 'account')->create(['type' => NotificationType::LESSON_REMINDER, 'created_at' => now()->subMinutes(5)]);
        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.today_unread_count', 2);

        Notification::factory()->daysAgo(2)->read()->for($this->user, 'account')->create(['type' => NotificationType::CHECK_IN]);

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 6)
            ->assertJsonPath('data.category_counts', [NotificationCategory::PT => 3, NotificationCategory::NOTICE => 2, NotificationCategory::EVENT => 0]);

        Notification::factory()->for($this->user, 'account')->create(['type' => NotificationType::NOTICE_PUBLISHED, 'created_at' => today()->subSecond()]);
        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 3)
            ->assertJsonPath('data.today_unread_count', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다가오는_일정을_조회할_수_있다()
    {
        $this->travelTo(today()->setTime(12, 0));

        $seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $seolleung->id, 'user_id' => $this->user->id]);

        $this->createLessonAt(today()->setTime(13, 0), ['status' => LessonStatus::CANCELED]);
        $this->createLessonAt(today()->setTime(13, 30), [], CenterUser::factory()->create(['center_id' => $this->gangnam->id]));
        $this->createLessonAt(today()->setTime(9, 0));
        $seolleungLesson = $this->createLessonAt(today()->setTime(15, 0), [], $seolleungCenterUser);
        $this->createLessonAt(today()->setTime(19, 0));

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.id', $seolleungLesson->id)
            ->assertJsonPath('data.upcoming_lesson.center.name', '짐무드 선릉점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다가오는_일정이_없으면_빈_값을_받는다()
    {
        $this->createLesson([], CenterUser::factory()->create(['center_id' => $this->gangnam->id]));
        $this->createLesson(['status' => LessonStatus::CANCELED]);

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_모든_알림을_읽음으로_바꿀_수_있다()
    {
        $this->freezeSecond();

        $unreadNotifications = Notification::factory()->count(2)->for($this->user, 'account')->create();
        $readAt = now()->subDay()->format('Y-m-d H:i:s');
        $readNotification = $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['read_at' => $readAt]);
        $othersNotification = $this->createNotification($this->other, NotificationType::NOTICE_PUBLISHED);

        $this->json('patch', '/api/notifications/read-all')->assertStatus(200);

        $unreadNotifications->each(fn (Notification $notification) => $this->assertEquals(now()->format('Y-m-d H:i:s'), $notification->refresh()->read_at));
        $this->assertEquals($readAt, $readNotification->refresh()->read_at);
        $this->assertNull($othersNotification->refresh()->read_at);

        $this->json('get', '/api/notifications/summary')->assertStatus(200)->assertJsonPath('data.unread_count', 0)->assertJsonPath('data.today_unread_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_누른_알림_한_건을_읽음으로_바꿀_수_있다()
    {
        $this->freezeSecond();

        $tappedNotification = $this->createNotification($this->user, NotificationType::JOURNAL_WRITTEN);
        $otherNotification = $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED);

        $this->json('patch', "/api/notifications/{$tappedNotification->id}/read")->assertStatus(200);

        $this->assertEquals([now()->format('Y-m-d H:i:s'), null], [$tappedNotification->refresh()->read_at, $otherNotification->refresh()->read_at]);
        $this->json('get', '/api/notifications/summary')->assertStatus(200)->assertJsonPath('data.unread_count', 1)->assertJsonPath('data.today_unread_count', 1);

        $readAt = $tappedNotification->read_at;
        $this->travel(5)->minutes();
        $this->json('patch', "/api/notifications/{$tappedNotification->id}/read")->assertStatus(200);
        $this->assertEquals($readAt, $tappedNotification->refresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_남의_알림을_읽음으로_바꿀_수_없다()
    {
        $othersNotification = $this->createNotification($this->other, NotificationType::NOTICE_PUBLISHED);
        $trainerNotification = $this->createNotification($this->trainer, NotificationType::LESSON_REMINDER);

        foreach ([$othersNotification, $trainerNotification] as $notification) {
            $this->json('patch', "/api/notifications/{$notification->id}/read")->assertStatus(403)->assertJsonPath('message', '내 알림만 읽을 수 있습니다.');
            $this->assertNull($notification->refresh()->read_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_알림_목록을_조회할_수_있다()
    {
        $lessonReminder = $this->createNotificationDaysAgo($this->trainer, NotificationType::LESSON_REMINDER, 1);
        $journalMissing = $this->createNotificationDaysAgo($this->trainer, NotificationType::JOURNAL_MISSING, 2);
        $notice = $this->createNotificationDaysAgo($this->trainer, NotificationType::NOTICE_PUBLISHED, 3);
        $this->createNotificationDaysAgo($this->trainer, NotificationType::NOTICE_PUBLISHED, 31);
        $this->createNotification($this->user, NotificationType::LESSON_REMINDER);

        $this->actingAs($this->trainer);

        $this->assertEquals([$lessonReminder->id, $journalMissing->id, $notice->id], $this->getListIds('/api/trainer/notifications'));
        $this->assertEquals([$lessonReminder->id, $journalMissing->id], $this->getListIds('/api/trainer/notifications', ['category' => NotificationCategory::PT]));
        $this->assertEquals([$notice->id], $this->getListIds('/api/trainer/notifications', ['category' => NotificationCategory::NOTICE]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다가오는_일정을_조회할_수_있다()
    {
        $this->travelTo(today()->setTime(12, 0));

        $seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);
        $this->createLessonAt(today()->setTime(13, 0), [], CenterUser::factory()->create(['center_id' => $this->gangnam->id]), Trainer::factory()->create());
        $this->createLessonAt(today()->setTime(14, 0), ['status' => LessonStatus::CANCELED]);
        $upcomingLesson = $this->createLessonAt(today()->setTime(19, 0));
        $this->createLessonAt(today()->addDay()->setTime(10, 0), [], CenterUser::factory()->create(['center_id' => $seolleung->id]));

        $this->actingAs($this->trainer);

        $this->json('get', '/api/trainer/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.id', $upcomingLesson->id)
            ->assertJsonPath('data.upcoming_lesson.center_user_id', $this->centerUser->id)
            ->assertJsonPath('data.upcoming_lesson.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_모든_알림을_읽음으로_바꿀_수_있다()
    {
        $trainerNotification = $this->createNotification($this->trainer, NotificationType::LESSON_REMINDER);
        $userNotification = $this->createNotification($this->user, NotificationType::LESSON_REMINDER);

        $this->actingAs($this->trainer);

        $this->json('patch', '/api/trainer/notifications/read-all')->assertStatus(200);

        $this->assertNotNull($trainerNotification->refresh()->read_at);
        $this->assertNull($userNotification->refresh()->read_at);
        $this->json('get', '/api/trainer/notifications/summary')->assertStatus(200)->assertJsonPath('data.unread_count', 0)->assertJsonPath('data.today_unread_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_누른_알림_한_건을_읽음으로_바꿀_수_있다()
    {
        $tappedNotification = $this->createNotification($this->trainer, NotificationType::LESSON_REMINDER);
        $otherNotification = $this->createNotification($this->trainer, NotificationType::JOURNAL_MISSING);
        $userNotification = $this->createNotification($this->user, NotificationType::LESSON_REMINDER);

        $this->actingAs($this->trainer);

        $this->json('patch', "/api/trainer/notifications/{$tappedNotification->id}/read")->assertStatus(200);
        $this->assertNotNull($tappedNotification->refresh()->read_at);
        $this->assertNull($otherNotification->refresh()->read_at);

        $this->json('patch', "/api/trainer/notifications/{$userNotification->id}/read")->assertStatus(403)->assertJsonPath('message', '내 알림만 읽을 수 있습니다.');
        $this->assertNull($userNotification->refresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_알림_API를_쓸_수_없다()
    {
        $this->assertEquals($this->user->id, $this->trainer->id);
        $this->actingAs($this->trainer);

        foreach ($this->getRoleRoutes('/api') as [$method, $uri]) {
            $this->json($method, $uri, ['token' => 'device-token'])->assertStatus(401);
        }

        $this->assertEquals(0, PushToken::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_알림_API를_쓸_수_없다()
    {
        foreach ($this->getRoleRoutes('/api/trainer') as [$method, $uri]) {
            $this->json($method, $uri, ['token' => 'device-token'])
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        $this->assertEquals(0, PushToken::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_알림_API를_쓸_수_없다()
    {
        $this->actingAs($this->owner);

        foreach ($this->getRoleRoutes('/api') as [$method, $uri]) {
            $this->json($method, $uri, ['token' => 'device-token'])
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }

        foreach ($this->getRoleRoutes('/api/trainer') as [$method, $uri]) {
            $this->json($method, $uri, ['token' => 'device-token'])
                ->assertStatus(401)
                ->assertJson(['message' => Constants::UNAUTHORIZED_MESSAGE]);
        }
    }

    private function getRoleRoutes(string $prefix): array
    {
        return [
            ['get', "{$prefix}/notifications"],
            ['get', "{$prefix}/notifications/summary"],
            ['patch', "{$prefix}/notifications/read-all"],
            ['patch', "{$prefix}/notifications/1/read"],
            ['get', "{$prefix}/notification-settings"],
            ['patch', "{$prefix}/notification-settings"],
            ['post', "{$prefix}/push-tokens"],
            ['delete', "{$prefix}/push-tokens"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_type을_조회할_수_있다()
    {
        $this->createNotification($this->user, NotificationType::LESSON_REMINDER);

        $this->json('get', '/api/notifications')->assertStatus(200)->assertJsonPath('data.0.type', NotificationType::LESSON_REMINDER);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_category를_조회할_수_있다()
    {
        $this->createNotificationDaysAgo($this->user, NotificationType::LESSON_REMINDER, 1);
        $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 2);
        $this->createNotificationDaysAgo($this->user, NotificationType::CHECK_IN, 3);

        $this->json('get', '/api/notifications')
            ->assertStatus(200)
            ->assertJsonPath('data.0.category', NotificationCategory::PT)
            ->assertJsonPath('data.1.category', NotificationCategory::NOTICE)
            ->assertJsonPath('data.2.category', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_title을_조회할_수_있다()
    {
        $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['title' => '5월 휴무 안내 (어린이날)']);

        $this->json('get', '/api/notifications')->assertStatus(200)->assertJsonPath('data.0.title', '5월 휴무 안내 (어린이날)');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_message를_조회할_수_있다()
    {
        $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['message' => '새 공지가 등록됐어요']);

        $this->json('get', '/api/notifications')->assertStatus(200)->assertJsonPath('data.0.message', '새 공지가 등록됐어요');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_read_at을_조회할_수_있다()
    {
        $this->freezeSecond();
        $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED);

        $this->json('get', '/api/notifications')->assertStatus(200)->assertJsonPath('data.0.read_at', null);

        $this->json('patch', '/api/notifications/read-all')->assertStatus(200);

        $this->json('get', '/api/notifications')->assertStatus(200)->assertJsonPath('data.0.read_at', now()->format('Y-m-d H:i:s'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_created_at을_조회할_수_있다()
    {
        $createdAt = now()->subMinutes(10)->startOfSecond();
        $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED, ['created_at' => $createdAt]);

        $responseCreatedAt = $this->json('get', '/api/notifications')->assertStatus(200)->json('data.0.created_at');

        $this->assertTrue(Carbon::parse($responseCreatedAt)->equalTo($createdAt));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_다가오는_일정의_트레이너와_센터를_조회할_수_있다()
    {
        $this->travelTo(today()->setTime(12, 0));
        $this->createLessonAt(today()->setTime(19, 0));

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.trainer.name', '김민수')
            ->assertJsonPath('data.upcoming_lesson.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.upcoming_lesson.scheduled_started_at', today()->setTime(19, 0)->format('Y-m-d H:i:s'));

        $this->trainer->delete();

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.trainer.name', '김민수');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다가오는_일정의_트레이너_마케팅_수신_동의를_볼_수_없다()
    {
        $this->travelTo(today()->setTime(12, 0));
        $this->trainer->update(['marketing_agreed_at' => now()->subMonth()]);
        $this->createLessonAt(today()->setTime(19, 0));

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.trainer.name', '김민수')
            ->assertJsonMissingPath('data.upcoming_lesson.trainer.marketing_agreed_at')
            ->assertJsonMissingPath('data.upcoming_lesson.trainer.contact');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_다가오는_일정의_회원을_조회할_수_있다()
    {
        $this->travelTo(today()->setTime(12, 0));
        $this->createLessonAt(today()->setTime(19, 0));

        $this->actingAs($this->trainer);

        $response = $this->json('get', '/api/trainer/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.upcoming_lesson.center_user.id', $this->centerUser->id)
            ->assertJsonPath('data.upcoming_lesson.center_user.name', '이지훈');

        $this->assertNull($response->json('data.upcoming_lesson.center_user.contact'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_알림을_받으면_목록에_저장되고_기기마다_푸시가_간다()
    {
        $this->fakeFcm();
        $phone = $this->createPushToken($this->user);
        $tablet = $this->createPushToken($this->user);
        $notice = NotifiableItem::withId(7);

        $this->sendNotice([$this->user], $notice);

        $notification = Notification::query()->sole();
        $this->assertEquals([$this->user->getMorphClass(), $this->user->id], [$notification->account_type, $notification->account_id]);
        $this->assertEquals(NotificationType::NOTICE_PUBLISHED, $notification->type);
        $this->assertEquals('5월 휴무 안내 (어린이날)', $notification->title);
        $this->assertEquals('새 공지가 등록됐어요', $notification->message);
        $this->assertEquals(NotifiableItem::MORPH_TYPE, $notification->notifiable_type);
        $this->assertEquals(7, $notification->notifiable_id);
        $this->assertNull($notification->read_at);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/prot-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer test-access-token'));

        $messages = $this->getSentMessages();
        $this->assertEqualsCanonicalizing([$phone->token, $tablet->token], array_keys($messages));

        foreach ($messages as $message) {
            $this->assertEquals('5월 휴무 안내 (어린이날)', $message['notification']['title']);
            $this->assertEquals('새 공지가 등록됐어요', $message['notification']['body']);
            $this->assertEquals('/news/7', $message['data']['url']);
            $this->assertSame((string) $notification->id, $message['data']['notification_id']);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 여러_사람이_받는_알림의_푸시는_받는_사람마다_자기_알림_id_를_싣는다()
    {
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $otherToken = $this->createPushToken($this->other);

        $this->sendNotice([$this->user, $this->other]);

        $notificationIds = Notification::query()->pluck('id', 'account_id');
        $messages = $this->getSentMessages();
        $this->assertEquals([(string) $notificationIds[$this->user->id], (string) $notificationIds[$this->other->id]], [$messages[$userToken->token]['data']['notification_id'], $messages[$otherToken->token]['data']['notification_id']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 아이폰_푸시는_기기_기본_알림음으로_울린다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->user);

        $this->sendNotice([$this->user]);

        $this->assertSame('default', data_get($this->getSentMessages()[$pushToken->token], 'apns.payload.aps.sound'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_트레이너앱_알림_화면_주소로_푸시를_받는다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->trainer);

        $this->sendLessonReminder([$this->trainer]);

        $this->assertEquals('/trainer/notifications', $this->getSentMessages()[$pushToken->token]['data']['url']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_id의_회원과_트레이너는_서로의_알림을_받지_않는다()
    {
        $this->fakeFcm();
        $this->assertEquals($this->user->id, $this->trainer->id);
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);

        $this->sendLessonReminder([$this->trainer]);

        $this->assertEquals(1, $this->trainer->notifications()->count());
        $this->assertEquals(0, $this->user->notifications()->count());
        $this->assertEquals([$trainerToken->token], array_keys($this->getSentMessages()));

        $notice = Notice::factory()->create(['center_id' => $this->gangnam->id]);
        $this->sendNotice([$this->user, $this->trainer], $notice);

        $this->assertEquals(1, $this->user->notifications()->count());
        $this->assertEquals(1, $this->trainer->notifications()->where('type', NotificationType::NOTICE_PUBLISHED)->count());
        Http::assertSentCount(3);
        $this->assertEquals("/news/{$notice->id}", $this->getSentMessages()[$userToken->token]['data']['url']);

        $this->assertEquals([NotificationType::NOTICE_PUBLISHED], collect($this->json('get', '/api/notifications')->assertStatus(200)->json('data'))->pluck('type')->all());
        $this->actingAs($this->trainer);
        $this->assertEqualsCanonicalizing(
            [NotificationType::LESSON_REMINDER, NotificationType::NOTICE_PUBLISHED],
            collect($this->json('get', '/api/trainer/notifications')->assertStatus(200)->json('data'))->pluck('type')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_꺼_둔_설정_항목의_알림을_받지_않는다()
    {
        $this->fakeFcm();
        $this->createPushToken($this->user);
        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::NEWS, 'is_enabled' => 0]);

        $this->sendNotice([$this->user]);

        $this->assertEquals(0, Notification::query()->count());
        Http::assertNothingSent();

        $this->sendLessonReminder([$this->user]);

        $this->assertEquals(NotificationType::LESSON_REMINDER, Notification::query()->sole()->type);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_푸시_알림_허용을_끄면_목록에만_알림이_남는다()
    {
        $this->fakeFcm();
        $this->createPushToken($this->user);
        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::PUSH, 'is_enabled' => 0]);

        $this->sendNotice([$this->user]);

        $this->assertEquals(1, $this->user->notifications()->count());
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_메시지_알림을_목록에_남기지_않고_푸시로만_받는다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->user);
        $conversation = NotifiableItem::withId(12);

        Notifier::send([$this->user], NotificationType::MESSAGE_RECEIVED, '김민수 트레이너', '내일 하체 운동 잊지 마세요', $conversation);

        $this->assertEquals(0, Notification::query()->count());
        Http::assertSentCount(1);
        $this->assertEquals('/messages/12', $this->getSentMessages()[$pushToken->token]['data']['url']);
        $this->assertArrayNotHasKey('notification_id', $this->getSentMessages()[$pushToken->token]['data']);

        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::MESSAGE, 'is_enabled' => 0]);

        Notifier::send([$this->user], NotificationType::MESSAGE_RECEIVED, '김민수 트레이너', '내일 뵐게요', $conversation);

        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_메시지_푸시를_누르면_트레이너앱_대화로_간다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->trainer);

        Notifier::send([$this->trainer], NotificationType::MESSAGE_RECEIVED, '이지훈', '오늘 수업 시간 바꿀 수 있을까요?', NotifiableItem::withId(12));

        $this->assertEquals('/trainer/messages/12', $this->getSentMessages()[$pushToken->token]['data']['url']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_예약_알림을_누르면_회원은_예약_상세로_트레이너는_수업_예약_승인_화면으로_간다()
    {
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $this->centerUser->id, 'trainer_id' => $this->trainer->id]);

        Notifier::send([$this->user], NotificationType::PT_BOOKING_ACCEPTED, '김민수 트레이너', 'PT 예약이 승인됐어요', $ptBooking);
        Notifier::send([$this->user], NotificationType::PT_BOOKING_REJECTED, '김민수 트레이너', 'PT 예약이 반려됐어요', $ptBooking);

        $this->assertEquals("/pt/requests/{$ptBooking->id}", $this->getSentMessages()[$userToken->token]['data']['url']);
        $this->assertEquals(["/pt/requests/{$ptBooking->id}"], collect($this->json('get', '/api/notifications')->assertStatus(200)->json('data'))->pluck('url')->unique()->values()->all());

        foreach ([NotificationType::PT_BOOKING_REQUESTED, NotificationType::PT_BOOKING_RESCHEDULED, NotificationType::PT_BOOKING_CANCELED] as $type) {
            Notifier::send([$this->trainer], $type, '이지훈', 'PT 예약을 신청했어요', $ptBooking);
        }

        $this->actingAs($this->trainer);
        $trainerNotifications = collect($this->json('get', '/api/trainer/notifications')->assertStatus(200)->json('data'));
        $this->assertCount(3, $trainerNotifications);
        $this->assertEquals(["/trainer/schedule/requests/{$ptBooking->id}"], $trainerNotifications->pluck('url')->unique()->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_30분_전_알림을_누르면_회원은_마이피티로_트레이너는_그_회원_상세로_간다()
    {
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);
        $lesson = $this->createLesson();
        $userDetailUrl = "/trainer/users/{$this->centerUser->id}";

        Notifier::send([$this->user], NotificationType::LESSON_REMINDER, '김민수 트레이너', '오늘 19:00 PT 30분 전이에요.', $lesson);
        Notifier::send([$this->trainer], NotificationType::LESSON_REMINDER, '이지훈', '오늘 19:00 PT 30분 전이에요.', $lesson);

        $this->assertEquals('/pt', $this->getSentMessages()[$userToken->token]['data']['url']);
        $this->assertEquals($userDetailUrl, $this->getSentMessages()[$trainerToken->token]['data']['url']);
        $this->assertEquals(['/pt'], $this->getListUrls('/api/notifications'));

        $this->actingAs($this->trainer);
        $this->assertEquals([$userDetailUrl], $this->getListUrls('/api/trainer/notifications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_미작성_일지_알림을_누르면_지난_수업_기록으로_회원_체크인과_담당_회원_등록_알림을_누르면_그_회원_상세로_간다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->trainer);
        $lesson = $this->createLesson(['status' => LessonStatus::COMPLETED]);
        $checkIn = CheckIn::factory()->create(['center_user_id' => $this->centerUser->id]);
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->centerUser->id]);
        $userDetailUrl = "/trainer/users/{$this->centerUser->id}";

        Notifier::send([$this->trainer], NotificationType::JOURNAL_MISSING, '아직 작성하지 않은 수업 일지가 있어요!', '놓치지 말고 일지를 작성해주세요', $lesson);
        $this->assertEquals('/trainer/lessons/records', $this->getSentMessages()[$pushToken->token]['data']['url']);

        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        $this->assertEquals($userDetailUrl, $this->getSentMessages()[$pushToken->token]['data']['url']);

        Notifier::send([$this->trainer], NotificationType::USER_ASSIGNED, '이지훈', '담당 회원으로 등록됐어요', $trainerUser);
        $this->assertEquals($userDetailUrl, $this->getSentMessages()[$pushToken->token]['data']['url']);

        $this->actingAs($this->trainer);
        $this->assertEquals([$userDetailUrl, $userDetailUrl, '/trainer/lessons/records'], $this->getListUrls('/api/trainer/notifications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_문의_답변_알림을_누르면_문의내역으로_가능시간_변경_알림을_누르면_그_트레이너_시간표로_간다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->user);
        $availability = Availability::factory()->create(['trainer_id' => $this->trainer->id, 'center_id' => $this->gangnam->id]);
        $scheduleUrl = "/trainers/{$this->trainer->id}/schedule";

        Notifier::send([$this->user], NotificationType::INQUIRY_ANSWERED, '스트롱핏 강남점', '문의에 답변이 등록됐어요', NotifiableItem::withId(5));
        $this->assertEquals('/mypage/inquiry/history', $this->getSentMessages()[$pushToken->token]['data']['url']);

        Notifier::send([$this->user], NotificationType::AVAILABILITY_CHANGED, '김민수 트레이너', 'PT 가능시간이 바뀌었어요', $availability);
        $this->assertEquals($scheduleUrl, $this->getSentMessages()[$pushToken->token]['data']['url']);

        $this->assertEquals([$scheduleUrl, '/mypage/inquiry/history'], $this->getListUrls('/api/notifications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 갈_화면이_없거나_삭제한_회원_탈퇴한_트레이너로_가는_알림은_카드를_눌러도_이동하지_않고_푸시는_알림_화면을_연다()
    {
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);

        // 상담 결과 알림은 그 상담의 상세로 간다
        Notifier::send([$this->user], NotificationType::CONSULTATION_ACCEPTED, '스트롱핏 강남점', '상담 신청이 수락됐어요', NotifiableItem::withId(7));
        $this->assertEquals('/pt/consult/7', $this->getSentMessages()[$userToken->token]['data']['url']);
        $this->assertEquals(['/pt/consult/7'], $this->getListUrls('/api/notifications'));

        $checkIn = CheckIn::factory()->create(['center_user_id' => $this->centerUser->id]);
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->centerUser->id]);
        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        Notifier::send([$this->trainer], NotificationType::USER_ASSIGNED, '이지훈', '담당 회원으로 등록됐어요', $trainerUser);
        Notifier::send([$this->trainer], NotificationType::LESSON_REMINDER, '이지훈', '오늘 19:00 PT 30분 전이에요.', $this->createLesson());
        $this->centerUser->delete();

        $this->actingAs($this->trainer);
        $this->assertEquals([null, null, null], $this->getListUrls('/api/trainer/notifications'));

        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        $this->assertEquals('/trainer/notifications', $this->getSentMessages()[$trainerToken->token]['data']['url']);

        $availability = Availability::factory()->create(['trainer_id' => $this->trainer->id, 'center_id' => $this->gangnam->id]);
        Notifier::send([$this->user], NotificationType::AVAILABILITY_CHANGED, '김민수 트레이너', 'PT 가능시간이 바뀌었어요', $availability);
        $this->assertEquals("/trainers/{$this->trainer->id}/schedule", $this->getSentMessages()[$userToken->token]['data']['url']);
        $this->trainer->delete();

        $this->actingAs($this->user);
        $this->assertEquals([null, '/pt/consult/7'], $this->getListUrls('/api/notifications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_지금_센터만_여는_화면으로_가는_알림은_알림_목록과_푸시에_그_화면의_센터를_싣는다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->trainer);
        $yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        CenterTrainer::factory()->create(['center_id' => $yeoksam->id, 'trainer_id' => $this->trainer->id]);
        $yeoksamUser = CenterUser::factory()->create(['center_id' => $yeoksam->id, 'name' => '서지안']);
        $lesson = $this->createLesson(['status' => LessonStatus::COMPLETED], $yeoksamUser);
        $checkIn = CheckIn::factory()->create(['center_user_id' => $yeoksamUser->id]);
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $yeoksamUser->id]);
        $notice = Notice::factory()->create(['center_id' => $yeoksam->id]);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $yeoksamUser->id, 'trainer_id' => $this->trainer->id]);
        $this->assertNotEquals($yeoksam->id, $this->trainer->center_id);

        $notifiables = [
            NotificationType::LESSON_REMINDER => $lesson,
            NotificationType::JOURNAL_MISSING => $lesson,
            NotificationType::CHECK_IN => $checkIn,
            NotificationType::USER_ASSIGNED => $trainerUser,
            NotificationType::NOTICE_PUBLISHED => $notice,
            NotificationType::EVENT_PUBLISHED => $notice,
            NotificationType::PT_BOOKING_REQUESTED => $ptBooking,
            NotificationType::PT_BOOKING_RESCHEDULED => $ptBooking,
            NotificationType::PT_BOOKING_CANCELED => $ptBooking,
        ];

        foreach ($notifiables as $type => $notifiable) {
            Notifier::send([$this->trainer], $type, '서지안', '역삼점 알림', $notifiable);
            $this->assertSame((string) $yeoksam->id, $this->getSentMessages()[$pushToken->token]['data']['center_id'], $type);
        }

        $this->actingAs($this->trainer);
        $notifications = collect($this->json('get', '/api/trainer/notifications')->assertStatus(200)->json('data'));
        $this->assertEqualsCanonicalizing(array_keys($notifiables), $notifications->pluck('type')->all());
        $this->assertSame(array_fill(0, count($notifiables), $yeoksam->id), $notifications->pluck('center_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_퇴사했거나_지운_센터의_알림은_센터를_싣지_않아_고르지_않고_그_화면을_연다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->trainer);
        $yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $seolleung = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 선릉점']);
        CenterTrainer::factory()->resigned()->create(['center_id' => $yeoksam->id, 'trainer_id' => $this->trainer->id]);
        CenterTrainer::factory()->create(['center_id' => $seolleung->id, 'trainer_id' => $this->trainer->id]);
        $ptBookings = collect([$yeoksam, $seolleung])->map(fn (Center $center) => PtBooking::factory()->create([
            'center_user_id' => CenterUser::factory()->create(['center_id' => $center->id])->id,
            'trainer_id' => $this->trainer->id,
        ]));
        $seolleung->delete();

        foreach ($ptBookings as $ptBooking) {
            Notifier::send([$this->trainer], NotificationType::PT_BOOKING_CANCELED, '서지안', 'PT 예약을 취소했어요', $ptBooking);
            $data = $this->getSentMessages()[$pushToken->token]['data'];
            $this->assertSame("/trainer/schedule/requests/{$ptBooking->id}", $data['url']);
            $this->assertArrayNotHasKey('center_id', $data);
        }

        $this->actingAs($this->trainer);
        $notifications = collect($this->json('get', '/api/trainer/notifications')->assertStatus(200)->json('data'));
        $this->assertEqualsCanonicalizing($ptBookings->map(fn (PtBooking $ptBooking) => "/trainer/schedule/requests/{$ptBooking->id}")->all(), $notifications->pluck('url')->all());
        $this->assertSame([null, null], $notifications->pluck('center_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_알림과_센터와_상관없는_화면이나_갈_곳이_없는_트레이너_알림은_센터를_싣지_않는다()
    {
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);
        $notice = Notice::factory()->create(['center_id' => $this->gangnam->id]);

        $this->sendNotice([$this->user], $notice);
        $this->assertArrayNotHasKey('center_id', $this->getSentMessages()[$userToken->token]['data']);
        Notifier::send([$this->user], NotificationType::LESSON_REMINDER, '김민수 트레이너', '오늘 19:00 PT 30분 전이에요.', $this->createLesson());
        $this->assertArrayNotHasKey('center_id', $this->getSentMessages()[$userToken->token]['data']);
        $userNotifications = collect($this->json('get', '/api/notifications')->assertStatus(200)->json('data'));
        $this->assertSame([null, null], $userNotifications->pluck('center_id')->all());

        Notifier::send([$this->trainer], NotificationType::MESSAGE_RECEIVED, '이지훈', '오늘 수업 시간 바꿀 수 있을까요?', NotifiableItem::withId(12));
        $this->assertArrayNotHasKey('center_id', $this->getSentMessages()[$trainerToken->token]['data']);

        $checkIn = CheckIn::factory()->create(['center_user_id' => $this->centerUser->id]);
        $this->centerUser->delete();
        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        $this->assertEquals('/trainer/notifications', $this->getSentMessages()[$trainerToken->token]['data']['url']);
        $this->assertArrayNotHasKey('center_id', $this->getSentMessages()[$trainerToken->token]['data']);

        $this->actingAs($this->trainer);
        $trainerNotification = $this->json('get', '/api/trainer/notifications')->assertStatus(200)->json('data.0');
        $this->assertEquals([NotificationType::CHECK_IN, null, null], [$trainerNotification['type'], $trainerNotification['url'], $trainerNotification['center_id']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴하면_알림을_받지_않는다()
    {
        $this->fakeFcm();
        $withdrawn = User::factory()->withdrawn()->create();
        $this->createPushToken($withdrawn);

        $this->sendNotice([$withdrawn]);

        $this->assertEquals(0, Notification::query()->count());
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_사건이_롤백되면_알림을_받지_않는다()
    {
        $this->fakeFcm();
        $this->createPushToken($this->user);

        try {
            DB::transaction(function () {
                $this->sendNotice([$this->user]);

                throw new RuntimeException('사건 처리 실패');
            });
        } catch (RuntimeException) {
        }

        $this->assertEquals(0, Notification::query()->count());
        Http::assertNothingSent();

        DB::transaction(fn () => $this->sendNotice([$this->user]));

        $this->assertEquals(1, Notification::query()->count());
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_없어진_기기_토큰이면_토큰이_지워진다()
    {
        $unregistered = $this->createPushToken($this->user);
        $invalid = $this->createPushToken($this->user);
        $alive = $this->createPushToken($this->user);

        $fcmError = fn (int $status, string $errorCode) => Http::response([
            'error' => [
                'code' => $status,
                'status' => $status === 404 ? 'NOT_FOUND' : 'INVALID_ARGUMENT',
                'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => $errorCode]],
            ],
        ], $status);

        $this->fakeFcm(fn (Request $request) => match ($request['message']['token']) {
            $unregistered->token => $fcmError(404, 'UNREGISTERED'),
            $invalid->token => $fcmError(400, 'INVALID_ARGUMENT'),
            default => Http::response(['name' => 'projects/prot-test/messages/1']),
        });

        $this->sendNotice([$this->user]);

        $this->assertModelMissing($unregistered);
        $this->assertModelMissing($invalid);
        $this->assertModelExists($alive);
        Http::assertSentCount(3);
        $this->assertEquals(1, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_푸시가_다른_이유로_실패해도_기기_토큰이_남는다()
    {
        $pushToken = $this->createPushToken($this->user);
        $this->fakeFcm(fn () => Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503));

        try {
            $this->sendNotice([$this->user]);
            $this->fail('FCM 실패가 예외로 나지 않았습니다.');
        } catch (RequestException $exception) {
            $this->assertEquals(503, $exception->response->status());
        }

        $this->assertModelExists($pushToken);
        $this->assertEquals(1, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function FCM_이_접근_토큰을_거절하면_캐시한_토큰을_지워_다시_받게_한다()
    {
        $pushToken = $this->createPushToken($this->user);
        $this->fakeFcm(fn () => Http::response(['error' => ['code' => 401, 'status' => 'UNAUTHENTICATED']], 401));

        try {
            $this->sendNotice([$this->user]);
            $this->fail('FCM 401 이 예외로 나지 않았습니다.');
        } catch (RequestException $exception) {
            $this->assertEquals(401, $exception->response->status());
        }

        $this->assertFalse(Cache::has(Fcm::ACCESS_TOKEN_CACHE_KEY));
        $this->assertModelExists($pushToken);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_받는_사람에_두_번_들어가도_알림을_한_번만_받는다()
    {
        $this->fakeFcm();
        $this->createPushToken($this->user);

        $this->sendNotice([$this->user, $this->user->fresh(), null]);

        $this->assertEquals(1, Notification::query()->count());
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 알림_문구가_칸보다_길면_잘라서_저장하고_보낸다()
    {
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->user);

        Notifier::send([$this->user], NotificationType::CONSULTATION_REJECTED, str_repeat('가', 120), '상담 신청이 반려됐어요. ' . str_repeat('나', 600));

        $notification = Notification::query()->sole();
        $this->assertEquals(Notification::TITLE_MAX_LENGTH, mb_strlen($notification->title));
        $this->assertEquals(Notification::MESSAGE_MAX_LENGTH, mb_strlen($notification->message));
        $this->assertEquals($notification->message, $this->getSentMessages()[$pushToken->token]['notification']['body']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 알림_종류_48개는_모두_분류와_설정_항목과_목록_저장이_정해져_있다()
    {
        $this->assertCount(48, NotificationType::getValues());

        foreach (NotificationType::getValues() as $type) {
            $category = NotificationType::getCategory($type);
            $settingType = NotificationType::getSettingType($type);

            $this->assertTrue($category === null || in_array($category, NotificationCategory::getValues(), true), $type);
            $this->assertTrue($settingType === null || in_array($settingType, NotificationSettingType::getValues(), true), $type);
            $this->assertNotNull(NotificationType::getLabel($type), $type);
        }

        $this->assertEquals([NotificationType::MESSAGE_RECEIVED], collect(NotificationType::getValues())->reject(fn (string $type) => NotificationType::isListed($type))->values()->all());
        $this->assertEquals([NotificationType::NOTICE_PUBLISHED], NotificationType::typesOf(NotificationCategory::NOTICE));

        $this->expectException(InvalidArgumentException::class);
        Notifier::send([$this->user], 'UNKNOWN', '제목', '문구');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마케팅_알림은_야간에_푸시를_보내지_않는다()
    {
        $this->assertFalse(SendNotification::isQuietTime(today()->setTime(20, 59)));
        $this->assertTrue(SendNotification::isQuietTime(today()->setTime(21, 0)));
        $this->assertTrue(SendNotification::isQuietTime(today()->setTime(7, 59)));
        $this->assertFalse(SendNotification::isQuietTime(today()->setTime(8, 0)));

        $this->assertEquals([NotificationType::EVENT_PUBLISHED], collect(NotificationType::getValues())->filter(fn (string $type) => NotificationType::isMarketing($type))->values()->all());

        $this->fakeFcm();
        $this->user->update(['marketing_agreed_at' => now()]);
        PushToken::factory()->for($this->user, 'account')->create();
        $this->travelTo(today()->setTime(21, 0));

        Notifier::send([$this->user], NotificationType::EVENT_PUBLISHED, '여름맞이 특별 할인!', '새 이벤트가 등록됐어요');

        $this->assertEquals(1, Notification::query()->where('type', NotificationType::EVENT_PUBLISHED)->count());
        $this->assertEquals([], $this->getSentMessages());
    }

    private function runLessonReminders(): void
    {
        $this->artisan('notifications:lesson-reminders')->assertSuccessful();
    }

    private function createReminderLesson(array $attributes = [], ?CenterUser $centerUser = null): Lesson
    {
        $this->travelTo(today()->setTime(18, 35));

        return $this->createLessonAt(today()->setTime(19, 0), ['created_at' => now()->subHour(), ...$attributes], $centerUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업_30분_전에_알림을_받는다()
    {
        $lesson = $this->createReminderLesson();

        $this->runLessonReminders();

        $notification = $this->user->notifications()->sole();
        $this->assertEquals(NotificationType::LESSON_REMINDER, $notification->type);
        $this->assertEquals('김민수 트레이너', $notification->title);
        $this->assertEquals('오늘 19:00 PT 30분 전이에요.', $notification->message);
        $this->assertEquals($lesson->getMorphClass(), $notification->notifiable_type);
        $this->assertEquals($lesson->id, $notification->notifiable_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업_30분_전에_알림을_받는다()
    {
        $lesson = $this->createReminderLesson();

        $this->runLessonReminders();

        $notification = $this->trainer->notifications()->sole();
        $this->assertEquals(NotificationType::LESSON_REMINDER, $notification->type);
        $this->assertEquals('이지훈', $notification->title);
        $this->assertEquals('오늘 19:00 PT 30분 전이에요.', $notification->message);
        $this->assertEquals($lesson->id, $notification->notifiable_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_수업의_30분_전_알림을_한_번만_받는다()
    {
        $this->createReminderLesson();

        $this->runLessonReminders();
        $this->travel(1)->minutes();
        $this->runLessonReminders();

        $this->assertEquals($this->user->id, $this->trainer->id);
        $this->assertEquals(1, $this->user->notifications()->count());
        $this->assertEquals(1, $this->trainer->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_취소된_수업의_30분_전_알림을_받지_않는다()
    {
        $this->createReminderLesson(['status' => LessonStatus::CANCELED]);
        $this->createReminderLesson(['status' => LessonStatus::IN_PROGRESS, 'started_at' => now()->format('Y-m-d H:i:s')]);

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30분_안에_잡힌_수업의_30분_전_알림을_받지_않는다()
    {
        $this->travelTo(today()->setTime(18, 45));

        $this->createLessonAt(today()->setTime(19, 0), ['created_at' => today()->setTime(18, 40)]);
        $this->createLessonAt(today()->setTime(19, 20), ['created_at' => now()->subHour()]);

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_앱과_이어지지_않았으면_수업_알림을_받지_않는다()
    {
        $unlinkedCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'name' => '송예진']);
        $this->createReminderLesson([], $unlinkedCenterUser);

        $this->runLessonReminders();

        $notification = Notification::query()->sole();
        $this->assertTrue($notification->account->is($this->trainer));
        $this->assertEquals('송예진', $notification->title);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_알림만_저장된_채_명령이_멈춘_수업의_30분_전_알림을_다음_분에_받는다()
    {
        $lesson = $this->createReminderLesson();

        $this->createNotification($this->user, NotificationType::LESSON_REMINDER, [
            'notifiable_type' => $lesson->getMorphClass(),
            'notifiable_id' => $lesson->id,
        ]);

        $this->travel(1)->minutes();
        $this->runLessonReminders();

        $this->assertEquals(1, $this->user->notifications()->count());
        $this->assertEquals($lesson->id, $this->trainer->notifications()->sole()->notifiable_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자정_넘어_시작하는_수업이면_내일_수업으로_알림을_받는다()
    {
        $this->travelTo(today()->setTime(23, 45));
        $this->createLessonAt(today()->addDay()->setTime(0, 10), ['created_at' => now()->subDay()]);

        $this->runLessonReminders();

        $this->assertEquals('내일 00:10 PT 30분 전이에요.', $this->user->notifications()->sole()->message);
    }

    private function updateLessonByAdmin(Lesson $lesson, string $startTime): void
    {
        $scheduledStartedAt = today()->setTimeFromTimeString($startTime);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/lessons/{$lesson->id}", [
            'status' => LessonStatus::SCHEDULED,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
        ])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30분_전_알림을_받은_뒤_관리자가_늦춘_수업의_알림을_새_시각_30분_전에_다시_받는다()
    {
        $lesson = $this->createReminderLesson();
        $this->runLessonReminders();
        $this->travelTo(today()->setTime(18, 40));
        $this->updateLessonByAdmin($lesson, '21:00');

        $this->travelTo(today()->setTime(20, 35));
        $this->runLessonReminders();
        $this->travel(1)->minutes();
        $this->runLessonReminders();

        // 사이의 한 건은 관리자 시각 변경 알림이다
        $moved = 'PT 수업 시간이 바뀌었어요 · ' . today()->format('n월 j일') . ' 21:00';
        $this->assertEquals(['오늘 19:00 PT 30분 전이에요.', $moved, '오늘 21:00 PT 30분 전이에요.'], $this->user->notifications()->oldest('id')->pluck('message')->all());
        $this->assertEquals(['오늘 19:00 PT 30분 전이에요.', $moved, '오늘 21:00 PT 30분 전이에요.'], $this->trainer->notifications()->oldest('id')->pluck('message')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_30분_안으로_옮긴_수업의_30분_전_알림을_받지_않는다()
    {
        $this->travelTo(today()->setTime(18, 45));
        $lesson = $this->createLessonAt(today()->setTime(21, 0), ['created_at' => now()->subDay()]);
        $this->updateLessonByAdmin($lesson, '19:00');

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->where('type', NotificationType::LESSON_REMINDER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_30분_안에_예정으로_되돌린_수업의_30분_전_알림을_받지_않는다()
    {
        $this->travelTo(today()->setTime(18, 45));
        $lesson = $this->createLessonAt(today()->setTime(19, 0), ['status' => LessonStatus::CANCELED, 'created_at' => now()->subDay()]);
        $this->updateLessonByAdmin($lesson, '19:00');

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->where('type', NotificationType::LESSON_REMINDER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_시각을_그대로_두고_고친_수업의_30분_전_알림을_받는다()
    {
        $lesson = $this->createReminderLesson();
        $this->updateLessonByAdmin($lesson, '19:00');

        $this->runLessonReminders();

        $this->assertEquals('오늘 19:00 PT 30분 전이에요.', $this->user->notifications()->sole()->message);
    }

    private function createLessonEndedHoursAgo(float $hoursAgo, ?CenterUser $centerUser = null): Lesson
    {
        $this->travelTo(Carbon::parse('2026-05-13 21:00:00'));
        $endedAt = now()->subMinutes((int) round($hoursAgo * 60));

        return $this->createLesson([
            'scheduled_started_at' => $endedAt->copy()->subMinutes(58)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $endedAt->copy()->addMinutes(2)->format('Y-m-d H:i:s'),
            'started_at' => $endedAt->copy()->subMinutes(58)->format('Y-m-d H:i:s'),
            'ended_at' => $endedAt->format('Y-m-d H:i:s'),
            'status' => LessonStatus::COMPLETED,
        ], $centerUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업이_끝나고_24시간이_지나도_일지가_없으면_알림을_받는다()
    {
        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id, 'name' => '박지영']);
        $noJournal = $this->createLessonEndedHoursAgo(25);
        $notWritten = $this->createLessonEndedHoursAgo(25, $parkJiyoung);
        LessonJournal::factory()->create(['lesson_id' => $notWritten->id]);

        $this->runLessonReminders();

        $notifications = $this->trainer->notifications()->where('type', NotificationType::JOURNAL_MISSING)->orderBy('notifiable_id')->get();
        $this->assertEquals([$noJournal->id, $notWritten->id], $notifications->pluck('notifiable_id')->all());
        $this->assertEquals([$noJournal->getMorphClass()], $notifications->pluck('notifiable_type')->unique()->values()->all());
        $this->assertEquals(['아직 작성하지 않은 수업 일지가 있어요!', '놓치지 말고 일지를 작성해주세요'], [$notifications[0]->title, $notifications[0]->message]);

        $this->travel(1)->minutes();
        $this->runLessonReminders();

        $this->assertEquals(2, $this->trainer->notifications()->count());
        $this->assertEquals(0, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일지를_쓴_수업의_미작성_알림을_받지_않는다()
    {
        $written = $this->createLessonEndedHoursAgo(25);
        LessonJournal::factory()->written()->create(['lesson_id' => $written->id]);
        $this->createLessonEndedHoursAgo(23);
        $this->createLessonEndedHoursAgo(48.5);

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->where('type', NotificationType::JOURNAL_MISSING)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30일이_지난_알림이_정리되면_다시_볼_수_없다()
    {
        $expired = $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 31);
        $kept = $this->createNotificationDaysAgo($this->user, NotificationType::NOTICE_PUBLISHED, 29);

        $this->artisan('model:prune', ['--model' => [Notification::class]])->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelExists($kept);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 스케줄에_알림_정리와_수업_알림이_있다()
    {
        $events = collect(app(Schedule::class)->events());

        $prune = $events->first(fn (Event $event) => Str::contains($event->command, 'model:prune') && Str::contains($event->command, 'Notification'));
        $this->assertEquals('0 4 * * *', $prune->expression);

        $lessonReminders = $events->first(fn (Event $event) => Str::contains($event->command, 'notifications:lesson-reminders'));
        $this->assertEquals('* * * * *', $lessonReminders->expression);
        $this->assertTrue($lessonReminders->withoutOverlapping);
        $this->assertEquals(5, $lessonReminders->expiresAt);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 스케줄에_30일_지난_실패한_큐_잡_정리가_있다()
    {
        $pruneFailed = collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => Str::contains($event->command, 'queue:prune-failed'));

        $this->assertNotNull($pruneFailed);
        $this->assertTrue(Str::contains($pruneFailed->command, '--hours=720'));
        $this->assertEquals('0 0 * * *', $pruneFailed->expression);
    }
    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_알림은_모두_누르면_열_주소가_있다()
    {
        $types = array_filter(NotificationType::getValues(), fn (string $type) => str_starts_with($type, 'OWNER_'));
        $this->assertCount(11, $types);

        foreach ($types as $type) {
            $this->assertStringStartsWith('/owner/', (string) NotificationType::getUrl($type, '', null, null, null), $type);
        }
    }

}
