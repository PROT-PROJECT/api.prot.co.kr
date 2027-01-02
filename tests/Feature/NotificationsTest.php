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

/*
 * 15 알림: 회원, 트레이너 알림 목록과 요약(칩 개수, 다가오는 일정), 모두 읽음, 알림 보내기(Notifier, 큐 잡, 기기 푸시),
 * 수업 30분 전 알림과 수업일지 미작성 알림 명령, 30일 지난 알림 정리. 알림 설정은 NotificationSettingsTest, 기기 토큰은 PushTokensTest 에 둔다.
 * 수업일지 도착 알림(작성완료)은 LessonJournalsTest 가 본다
 */
class NotificationsTest extends BaseTestCase
{
    private Center $gangnam;

    private Trainer $trainer;

    private Owner $owner;

    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        // 알림이 가리키는 행의 morph 이름 (AppServiceProvider 가 enforceMorphMap 이라 등록하지 않은 모델은 예외가 난다)
        Relation::morphMap([NotifiableItem::MORPH_TYPE => NotifiableItem::class]);

        $this->owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);

        // 회원 이지훈과 담당 트레이너 김민수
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

    // 명부 행(기본 이지훈)과 트레이너(기본 김민수)의 이용권으로 만든 수업
    private function createLesson(array $attributes = [], ?CenterUser $centerUser = null, ?Trainer $trainer = null): Lesson
    {
        $ptTicket = PtTicket::factory()->create([
            'center_user_id' => ($centerUser ?? $this->centerUser)->id,
            'trainer_id' => ($trainer ?? $this->trainer)->id,
        ]);

        return Lesson::factory()->for($ptTicket)->create($attributes);
    }

    // 예정 시각만 정한 수업 (끝나는 시각은 1시간 뒤)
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

    // 알림 목록 카드를 누르면 갈 주소 (최근 알림부터)
    private function getListUrls(string $uri): array
    {
        return collect($this->json('get', $uri)->assertStatus(200)->json('data'))->pluck('url')->all();
    }

    // $accounts 는 받는 계정 (회원 User, 트레이너 Trainer). null 은 빠진다
    // 트레이너 공지 알림은 게시글 센터를 읽어서(NotificationType::getCenterId) 트레이너가 받으면 표가 있는 공지(Notice)를 넘긴다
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
        // 같은 시각이면 나중에 만든 것이 먼저다
        $sameTime = $this->createNotification($this->user, NotificationType::EVENT_PUBLISHED, ['created_at' => now()->subHour()]);
        $this->createNotification($this->other, NotificationType::NOTICE_PUBLISHED);

        $this->assertEquals([$sameTime->id, $newer->id, $older->id], $this->getListIds('/api/notifications'));

        // 더보기는 per_page 로 받는다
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
        // 분류가 없는 종류는 "전체" 에만 보인다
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

        // 정리 스케줄이 돌기 전이어도 목록, 개수에 나오지 않는다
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
        // 자정 근처에 돌아도 "오늘" 이 흔들리지 않게 낮 12시로 둔다
        $this->travelTo(today()->setTime(12, 0));

        // 시더 이지훈과 같은 알림 (10분 전, 1시간 전 읽지 않음, 어제, 20일 전 읽음, 31일 전)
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

        // 오늘 개수는 고른 분류만 센다
        $this->json('get', '/api/notifications/summary', ['category' => NotificationCategory::PT])
            ->assertStatus(200)
            ->assertJsonPath('data.today_unread_count', 1)
            ->assertJsonPath('data.total_count', 4);

        // 오늘 읽지 않은 수는 읽은 오늘 알림을 빼고 센다 (오늘 제목 옆 개수)
        Notification::factory()->read()->for($this->user, 'account')->create(['type' => NotificationType::LESSON_REMINDER, 'created_at' => now()->subMinutes(5)]);
        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.today_unread_count', 2);

        // 분류가 없는 종류는 전체에만 들어간다
        Notification::factory()->daysAgo(2)->read()->for($this->user, 'account')->create(['type' => NotificationType::CHECK_IN]);

        $this->json('get', '/api/notifications/summary')
            ->assertStatus(200)
            ->assertJsonPath('data.total_count', 6)
            ->assertJsonPath('data.category_counts', [NotificationCategory::PT => 3, NotificationCategory::NOTICE => 2, NotificationCategory::EVENT => 0]);

        // 어제 받고 읽지 않은 알림(자정 바로 전)은 읽지 않은 수에만 들어가고 오늘 읽지 않은 수에는 들어가지 않는다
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

        // 다른 센터에서도 이어진 명부 행. 알림과 다가오는 일정은 모든 센터를 본다 (정해야할것 15-F7)
        $seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $seolleung->id, 'user_id' => $this->user->id]);

        $this->createLessonAt(today()->setTime(13, 0), ['status' => LessonStatus::CANCELED]);
        $this->createLessonAt(today()->setTime(13, 30), [], CenterUser::factory()->create(['center_id' => $this->gangnam->id]));
        // 이미 끝난 시각의 예정 수업은 다가오는 일정이 아니다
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
        // 알림 카드를 누르거나 푸시를 열면 그 알림만 읽음이 되어 오늘 개수와 종 아이콘 점이 줄어든다
        $this->freezeSecond();

        $tappedNotification = $this->createNotification($this->user, NotificationType::JOURNAL_WRITTEN);
        $otherNotification = $this->createNotification($this->user, NotificationType::NOTICE_PUBLISHED);

        $this->json('patch', "/api/notifications/{$tappedNotification->id}/read")->assertStatus(200);

        $this->assertEquals([now()->format('Y-m-d H:i:s'), null], [$tappedNotification->refresh()->read_at, $otherNotification->refresh()->read_at]);
        $this->json('get', '/api/notifications/summary')->assertStatus(200)->assertJsonPath('data.unread_count', 1)->assertJsonPath('data.today_unread_count', 1);

        // 이미 읽은 알림을 다시 눌러도 읽은 시각은 그대로다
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

        // 다른 센터 수업도 본다. 다른 트레이너 수업은 나오지 않는다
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

        // 회원 알림은 트레이너 경로로 읽을 수 없다
        $this->json('patch', "/api/trainer/notifications/{$userNotification->id}/read")->assertStatus(403)->assertJsonPath('message', '내 알림만 읽을 수 있습니다.');
        $this->assertNull($userNotification->refresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_알림_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 API 의 api 가드에서 통하지 않아 401 이다. 같은 id 의 회원(이지훈) 알림, 기기 토큰으로 읽히지 않는다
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
        // 회원 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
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

        // 대표 토큰(owner 가드)은 회원 API 의 api 가드, 트레이너 API 의 trainer 가드에서 통하지 않아 401 이다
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

    // 역할마다 같은 모양인 알림, 알림 설정, 기기 토큰 경로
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

        // 읽지 않은 알림은 null (카드 붉은 점), 모두 읽음 뒤에는 시각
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

        // 탈퇴한 트레이너도 trainer 가 비지 않는다 (Lesson 의 trainer 관계 withTrashed)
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

        // 마케팅 수신 동의는 본인, 관리자 응답에만 넣는다 (연락처와 같은 기준, 정해야할것 00-19)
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

        // 트레이너에게는 회원 연락처를 내려주지 않는다 (00 공통 규칙 연락처, 이메일)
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
        // 클래스 이름이 아닌 morph 이름으로 저장한다
        $this->assertEquals(NotifiableItem::MORPH_TYPE, $notification->notifiable_type);
        $this->assertEquals(7, $notification->notifiable_id);
        $this->assertNull($notification->read_at);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/prot-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer test-access-token'));

        $messages = $this->getSentMessages();
        $this->assertEqualsCanonicalizing([$phone->token, $tablet->token], array_keys($messages));

        // 공지 게시 알림은 누르면 그 게시글로 가고, 앱이 그 알림을 읽음으로 바꾸게 목록에 남긴 알림 id 를 싣는다 (FCM data 값은 글자다)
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
        // APNs 는 소리를 실어 보내지 않으면 소리 없이 알림만 띄운다 (안드로이드는 앱이 만든 알림 채널의 소리로 울린다)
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
        // 회원 이지훈과 트레이너 김민수는 id 가 같다. 알림 목록과 기기 푸시는 계정 종류와 id 로 받는 사람을 찾는다
        $this->fakeFcm();
        $this->assertEquals($this->user->id, $this->trainer->id);
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);

        $this->sendLessonReminder([$this->trainer]);

        $this->assertEquals(1, $this->trainer->notifications()->count());
        $this->assertEquals(0, $this->user->notifications()->count());
        $this->assertEquals([$trainerToken->token], array_keys($this->getSentMessages()));

        // 회원에게 보내면 회원 기기로만 간다. 한 번에 두 계정에 보내도 각자 하나씩 받는다
        $notice = Notice::factory()->create(['center_id' => $this->gangnam->id]);
        $this->sendNotice([$this->user, $this->trainer], $notice);

        $this->assertEquals(1, $this->user->notifications()->count());
        $this->assertEquals(1, $this->trainer->notifications()->where('type', NotificationType::NOTICE_PUBLISHED)->count());
        Http::assertSentCount(3);
        $this->assertEquals("/news/{$notice->id}", $this->getSentMessages()[$userToken->token]['data']['url']);

        // 회원 화면 목록에는 트레이너 알림이 없고, 트레이너 화면 목록에는 회원 알림이 없다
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

        // 소식 공지(NEWS)를 끄면 공지 알림은 목록에도 남지 않고 푸시도 가지 않는다 (정해야할것 15-F2)
        $this->sendNotice([$this->user]);

        $this->assertEquals(0, Notification::query()->count());
        Http::assertNothingSent();

        // 설정 항목이 없는 수업 30분 전은 그대로 받는다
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
        // 목록에 남긴 알림이 없어 읽음으로 바꿀 알림 id 를 싣지 않는다
        $this->assertArrayNotHasKey('notification_id', $this->getSentMessages()[$pushToken->token]['data']);

        // 트레이너 메시지를 끄면 푸시도 가지 않는다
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
        // 승인, 반려는 회원 예약 상세, 신청, 변경, 취소는 트레이너 수업 예약 승인 화면이다 (Figma 수정본 12-04). 알림 목록 카드와 푸시가 같은 주소다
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
        // 두 앱 알림 화면의 다가오는 일정 줄과 같은 곳이다 (사용자 지시 12-11, 정해야할것 연동-30). 알림 목록 카드와 푸시가 같은 주소다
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
        // 사용자 지시 12-11 (정해야할것 연동-30)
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
        // 사용자 지시 12-11 (정해야할것 연동-30)
        $this->fakeFcm();
        $pushToken = $this->createPushToken($this->user);
        $availability = Availability::factory()->create(['trainer_id' => $this->trainer->id, 'center_id' => $this->gangnam->id]);
        $scheduleUrl = "/trainers/{$this->trainer->id}/schedule";

        Notifier::send([$this->user], NotificationType::INQUIRY_ANSWERED, '스트롱핏 강남점', '문의에 답변이 등록됐어요', NotifiableItem::withId(5));
        $this->assertEquals('/mypage/inquiry/history', $this->getSentMessages()[$pushToken->token]['data']['url']);

        Notifier::send([$this->user], NotificationType::AVAILABILITY_CHANGED, '김민수 트레이너', 'PT 가능시간이 바뀌었어요', $availability);
        $this->assertEquals($scheduleUrl, $this->getSentMessages()[$pushToken->token]['data']['url']);

        // 목록은 가리키는 행의 값으로 주소를 만드는 알림만 그 행을 받아서, 표가 없는 테스트 행(NotifiableItem)을 가리키는 알림이 같이 있어도 받는다
        $this->assertEquals([$scheduleUrl, '/mypage/inquiry/history'], $this->getListUrls('/api/notifications'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 갈_화면이_없거나_삭제한_회원_탈퇴한_트레이너로_가는_알림은_카드를_눌러도_이동하지_않고_푸시는_알림_화면을_연다()
    {
        // 상담 수락, 반려는 상담 결과를 보여 주는 회원 화면이 없다
        // 대표가 센터에서 삭제한 회원(명부 행 soft delete)의 회원 상세와 탈퇴한 트레이너의 시간표는 API 가 404 라서 앱이 다시시도 화면으로 옮긴다
        $this->fakeFcm();
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->trainer);

        // 상담 결과 알림은 그 상담의 상세로 간다
        Notifier::send([$this->user], NotificationType::CONSULTATION_ACCEPTED, '스트롱핏 강남점', '상담 신청이 수락됐어요', NotifiableItem::withId(7));
        $this->assertEquals('/pt/consult/7', $this->getSentMessages()[$userToken->token]['data']['url']);
        $this->assertEquals(['/pt/consult/7'], $this->getListUrls('/api/notifications'));

        // 트레이너가 회원 체크인, 담당 회원 등록, 수업 30분 전 알림을 받은 뒤 대표가 그 회원을 센터에서 삭제했다
        $checkIn = CheckIn::factory()->create(['center_user_id' => $this->centerUser->id]);
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->centerUser->id]);
        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        Notifier::send([$this->trainer], NotificationType::USER_ASSIGNED, '이지훈', '담당 회원으로 등록됐어요', $trainerUser);
        Notifier::send([$this->trainer], NotificationType::LESSON_REMINDER, '이지훈', '오늘 19:00 PT 30분 전이에요.', $this->createLesson());
        $this->centerUser->delete();

        $this->actingAs($this->trainer);
        $this->assertEquals([null, null, null], $this->getListUrls('/api/trainer/notifications'));

        // 푸시도 같은 기준이다 (보낼 때 이미 삭제한 회원이면 알림 화면을 연다)
        Notifier::send([$this->trainer], NotificationType::CHECK_IN, '이지훈', '체크인했어요', $checkIn);
        $this->assertEquals('/trainer/notifications', $this->getSentMessages()[$trainerToken->token]['data']['url']);

        // 회원이 가능시간 변경 알림을 받은 뒤 그 트레이너가 탈퇴했다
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
        // 여러 센터에서 일하는 트레이너가 지금 센터가 아닌 센터의 알림을 누르면 앱이 이 센터를 지금 센터로 고른 뒤 연다 (사용자 지시 12-11, 정해야할것 확정된 것 트레이너연동-28)
        // 김민수의 지금 센터는 강남점이고 역삼점에서도 일한다. 역삼점 회원 서지안의 수업, 출석, 담당 등록, 역삼점 게시글, 예약 신청 알림을 받는다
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

        // 푸시 data 의 센터도 글자다 (FCM data 값은 글자다)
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
        // 퇴사한 센터와 지운 센터는 지금 센터로 고를 수 없어 센터 고르기가 '근무 중인 헬스장만 선택할 수 있습니다.' 로 거절한다 (트레이너연동-28)
        // 센터를 싣지 않으면 앱은 고르지 않고 그 화면을 연다. 수업 예약 승인은 다른 센터 신청도 읽기 전용으로 보여 준다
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
        // 회원앱은 알림을 눌러도 헬스장을 바꾸지 않는다 (트레이너연동-28). 트레이너 대화는 지금 센터와 상관없이 열린다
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

        // 대표가 센터에서 삭제한 회원의 체크인 알림은 갈 곳이 없어(url null) 센터도 싣지 않는다. 푸시는 알림 화면을 연다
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

        // 커밋되면 그 뒤에 보낸다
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

        // 없어진 토큰만 지워지고 다른 기기 푸시와 알림 목록은 남는다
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

        // 큐 잡이 실패해 다시 돈다 (테스트의 sync 큐는 예외를 그대로 던진다). 목록 저장은 푸시보다 먼저라 남는다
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

        // 캐시에 남은 토큰이 만료됐거나 취소된 경우다. 지우지 않으면 50분 동안 모든 재시도가 같은 토큰으로 실패한다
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

        // 명부 user 가 빈 회원(앱 미연동)의 null 은 빠진다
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
    public function 알림_종류_49개는_모두_분류와_설정_항목과_목록_저장이_정해져_있다()
    {
        $this->assertCount(49, NotificationType::getValues());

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
        // 알림설정 안내 "야간(21:00~08:00)에는 마케팅 알림이 발송되지 않아요."
        $this->assertFalse(SendNotification::isQuietTime(today()->setTime(20, 59)));
        $this->assertTrue(SendNotification::isQuietTime(today()->setTime(21, 0)));
        $this->assertTrue(SendNotification::isQuietTime(today()->setTime(7, 59)));
        $this->assertFalse(SendNotification::isQuietTime(today()->setTime(8, 0)));

        // 마케팅 알림은 이벤트 게시다. 21시 직전에 큐에 넣은 알림이 21시를 넘겨 처리돼도 목록에만 남는다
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

    // 18:35 기준 25분 뒤(19:00) 시작하는, 1시간 전에 만든 예정 수업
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

        // 회원 이지훈과 트레이너 김민수는 id 가 같아도 각자 한 번씩 받는다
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

        // 시작 20분 전에 잡힌 수업은 "30분 전" 문구가 맞지 않는다
        $this->createLessonAt(today()->setTime(19, 0), ['created_at' => today()->setTime(18, 40)]);
        // 30분보다 멀리 있는 수업은 아직 보내지 않는다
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

        // 앞 분 명령이 회원 알림을 저장한 뒤 트레이너 알림을 보내기 전에 멈춘 상태
        $this->createNotification($this->user, NotificationType::LESSON_REMINDER, [
            'notifiable_type' => $lesson->getMorphClass(),
            'notifiable_id' => $lesson->id,
        ]);

        $this->travel(1)->minutes();
        $this->runLessonReminders();

        // 이미 있는지는 받는 사람마다 본다. 회원은 다시 받지 않고 트레이너는 받는다 (둘은 id 가 같아 계정 종류까지 본다)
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
        // 18:35 에 19:00 수업 알림을 받은 뒤 18:40 에 관리자가 수업을 21:00 으로 늦춘다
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
        // 18:45 에 어제 잡은 21:00 수업을 19:00 으로 당긴다. 시작 15분 전에 옮긴 수업이라 "30분 전" 문구가 맞지 않는다
        $this->travelTo(today()->setTime(18, 45));
        $lesson = $this->createLessonAt(today()->setTime(21, 0), ['created_at' => now()->subDay()]);
        $this->updateLessonByAdmin($lesson, '19:00');

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->where('type', NotificationType::LESSON_REMINDER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_30분_안에_예정으로_되돌린_수업의_30분_전_알림을_받지_않는다()
    {
        // 18:45 에 관리자가 어제 취소된 19:00 수업을 시각 그대로 예정으로 되돌린다. 시작 15분 전에 다시 잡힌 수업이라 "30분 전" 문구가 맞지 않는다
        $this->travelTo(today()->setTime(18, 45));
        $lesson = $this->createLessonAt(today()->setTime(19, 0), ['status' => LessonStatus::CANCELED, 'created_at' => now()->subDay()]);
        $this->updateLessonByAdmin($lesson, '19:00');

        $this->runLessonReminders();

        $this->assertEquals(0, Notification::query()->where('type', NotificationType::LESSON_REMINDER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_시각을_그대로_두고_고친_수업의_30분_전_알림을_받는다()
    {
        // 18:35 에 관리자가 19:00 수업의 메모만 고친다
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
        // 일지가 없는 수업과 시작만 하고 작성완료하지 않은 일지(written_at 이 빈)가 있는 수업. 둘 다 25시간 전에 끝났다
        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id, 'name' => '박지영']);
        $noJournal = $this->createLessonEndedHoursAgo(25);
        $notWritten = $this->createLessonEndedHoursAgo(25, $parkJiyoung);
        LessonJournal::factory()->create(['lesson_id' => $notWritten->id]);

        $this->runLessonReminders();

        $notifications = $this->trainer->notifications()->where('type', NotificationType::JOURNAL_MISSING)->orderBy('notifiable_id')->get();
        $this->assertEquals([$noJournal->id, $notWritten->id], $notifications->pluck('notifiable_id')->all());
        $this->assertEquals([$noJournal->getMorphClass()], $notifications->pluck('notifiable_type')->unique()->values()->all());
        $this->assertEquals(['아직 작성하지 않은 수업 일지가 있어요!', '놓치지 말고 일지를 작성해주세요'], [$notifications[0]->title, $notifications[0]->message]);

        // 명령을 다시 돌려도 늘지 않고, 회원에게는 가지 않는다
        $this->travel(1)->minutes();
        $this->runLessonReminders();

        $this->assertEquals(2, $this->trainer->notifications()->count());
        $this->assertEquals(0, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일지를_쓴_수업의_미작성_알림을_받지_않는다()
    {
        // 일지를 작성완료한 수업, 끝난 지 23시간인 수업, 48시간 넘게 지난 수업 (처음 배포할 때 지난 수업 알림이 한꺼번에 생기지 않는다)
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
        // 돌던 schedule:run 이 죽어 잠금이 남아도 몇 분 뒤 다시 돈다 (기본값 1440분이면 하루 동안 수업 알림이 멈춘다)
        $this->assertEquals(5, $lessonReminders->expiresAt);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 스케줄에_30일_지난_실패한_큐_잡_정리가_있다()
    {
        // 실패한 푸시 잡에는 알림 제목과 메시지 글이 담겨 있어 기간 없이 남기지 않는다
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
