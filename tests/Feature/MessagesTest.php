<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\MessageType;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\TrainerUserSource;
use App\Models\Block;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\Message;
use App\Models\Notification;
use App\Models\PtBooking;
use App\Models\TrainerUser;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\PushToken;
use App\Models\Review;
use App\Models\Trainer;
use App\Models\TrainerBlock;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Utils\Constants;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use App\Models\CenterTrainer;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 12 메시지의 메시지: 회원, 트레이너, 대표의 메시지 목록과 보내기, 트레이너와 대표의 대화 열기, 메시지 Resource,
 * 차단한 트레이너의 수업 안내 카드(수업 종료, 수업일지 도착), 후기 등록, 메시지 푸시와 후기 알림.
 * 회원 대화 목록과 관리자 대화는 ConversationsTest, 차단 목록은 BlocksTest, 수업 종료 API 로 만드는 수업 종료 카드는 LessonsTest, 수업일지 작성완료로 만드는 수업일지 도착 카드는 LessonJournalsTest 가 본다
 */
class MessagesTest extends BaseTestCase
{
    use CreatesConversations;

    // 이지훈과 김민수의 강남점 대화
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
        $this->fakeFcm();

        $this->conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);
    }

    private function getMessages(User|Trainer|Owner $account, Conversation $conversation, array $data = [])
    {
        return $this->actingAs($account)->json('get', self::getPathPrefix($account) . "/conversations/{$conversation->id}/messages", $data);
    }

    private function sendMessage(User|Trainer|Owner $account, Conversation $conversation, array $data)
    {
        return $this->actingAs($account)->json('post', self::getPathPrefix($account) . "/conversations/{$conversation->id}/messages", $data);
    }

    // 메시지를 보낸 계정의 종류와 id
    private static function getSenderKey(Message $message): array
    {
        return [$message->sender_type, $message->sender_id];
    }

    private static function getAccountKey(User|Trainer|Owner $account): array
    {
        return [$account->getMorphClass(), $account->id];
    }

    // 이지훈의 김민수 완료 수업
    private function createCompletedLesson(?CenterUser $centerUser = null, ?Trainer $trainer = null, array $attributes = []): Lesson
    {
        $ptTicket = PtTicket::factory()->for($centerUser ?? $this->leeJihoon)->create(['trainer_id' => ($trainer ?? $this->kimMinsu)->id]);

        return Lesson::factory()->for($ptTicket)->completed()->create($attributes);
    }

    public function test_send_requires_assigned_trainer_but_history_and_lesson_notices_remain(): void
    {
        // PT 이용권이 끝났고 남은 수업, 대기 신청이 없다
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'expired_on' => '2026-05-11']);
        $this->createMessage($this->conversation, $this->kimMinsu);

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])->assertForbidden()->assertJsonPath('message', Conversation::UNASSIGNED_TRAINER_MESSAGE);
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])->assertForbidden()->assertJsonPath('message', Conversation::UNASSIGNED_USER_MESSAGE);

        foreach ([$this->user, $this->kimMinsu] as $account) {
            $this->getMessages($account, $this->conversation)->assertOk()->assertJsonCount(1, 'data');
            $this->actingAs($account)->json('get', self::getPathPrefix($account) . "/conversations/{$this->conversation->id}")->assertJsonPath('data.is_unassigned', 1);
        }

        // 지난 대화가 있으면 메시지 버튼으로 다시 열 수 있다
        $this->actingAs($this->user)->json('post', '/api/conversations', ['trainer_id' => $this->kimMinsu->id])->assertJsonPath('data.id', $this->conversation->id);
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/conversations', ['center_user_id' => $this->leeJihoon->id])->assertJsonPath('data.id', $this->conversation->id);

        // 마지막 수업의 일지는 담당이 끝난 뒤에도 도착한다
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create();
        $this->assertNotNull(Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED));
    }

    public function test_open_and_buttons_require_assigned_trainer_when_there_is_no_conversation(): void
    {
        $this->conversation->delete();
        TrainerUser::query()->delete();
        TrainerUser::query()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id, 'source' => TrainerUserSource::TICKET]);

        $this->actingAs($this->user)->json('post', '/api/conversations', ['trainer_id' => $this->kimMinsu->id])->assertJsonPath('message', Conversation::UNASSIGNED_TRAINER_MESSAGE);
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/conversations', ['center_user_id' => $this->leeJihoon->id])->assertJsonPath('message', Conversation::UNASSIGNED_USER_MESSAGE);
        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")->assertJsonPath('data.can_message', 0);
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/users/{$this->leeJihoon->id}")->assertJsonPath('data.can_message', 0);
        $this->assertDatabaseCount('conversations', 0);

        // 처음 신청한 회원은 연결 행이 없어도 대기 신청이 있으면 담당이다
        TrainerUser::query()->delete();
        PtBooking::factory()->create(['center_id' => $this->gangnam->id, 'center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'status' => PtBookingStatus::PENDING]);

        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")->assertJsonPath('data.can_message', 1);
        $conversationId = $this->actingAs($this->user)->json('post', '/api/conversations', ['trainer_id' => $this->kimMinsu->id])->assertJsonPath('success', true)->json('data.id');
        $this->sendMessage($this->user, Conversation::findOrFail($conversationId), ['type' => MessageType::TEXT, 'body' => '안녕하세요'])->assertJsonPath('success', true);
        $this->sendMessage($this->kimMinsu, Conversation::findOrFail($conversationId), ['type' => MessageType::TEXT, 'body' => '반갑습니다'])->assertJsonPath('success', true);
    }

    private function createPushToken(User|Trainer|Owner $account): PushToken
    {
        return PushToken::factory()->for($account, 'account')->create();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_메시지_목록을_최신순으로_조회할_수_있다()
    {
        $first = $this->createMessage($this->conversation, $this->user, ['body' => '오늘 수업 너무 좋았어요! 감사합니다 🙏']);
        $second = $this->createMessage($this->conversation, $this->kimMinsu, ['body' => '고생하셨어요 지훈님! 폼 많이 좋아졌어요 💪']);
        $lessonNotice = $this->createMessage($this->conversation, $this->kimMinsu, ['type' => MessageType::LESSON_ENDED, 'body' => null, 'lesson_id' => $this->createCompletedLesson()->id]);
        $latest = $this->createMessage($this->conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);

        $response = $this->getMessages($this->user, $this->conversation, ['per_page' => 2])->assertStatus(200)->assertJsonPath('meta.total', 4);

        $this->assertEquals([$latest->id, $lessonNotice->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals('김민수', $response->json('data.0.sender.name'));
        // 위로 올리면 이전 메시지를 받는다
        $this->assertEquals([$second->id, $first->id], collect($this->getMessages($this->user, $this->conversation, ['per_page' => 2, 'page' => 2])->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_대화가_아닌_메시지는_조회할_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $conversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $this->createMessage($conversation, $this->kimMinsu);

        $this->getMessages($this->user, $conversation)->assertStatus(403)->assertJsonPath('message', '참여하지 않은 대화입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 메시지_푸시에는_대화_원문을_싣지_않는다()
    {
        $pushToken = $this->createPushToken($this->kimMinsu);

        foreach ([
            ['type' => MessageType::TEXT, 'body' => '무릎 수술한 곳이 아파요'],
            ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('knee.jpg')],
        ] as $data) {
            $this->sendMessage($this->user, $this->conversation, $data)->assertStatus(200);
            $sent = $this->getSentMessages()[$pushToken->token];

            $this->assertSame(['body' => '새 메시지가 도착했어요.'], $sent['notification']);
            $this->assertStringNotContainsString('무릎', json_encode($sent, JSON_UNESCAPED_UNICODE));
        }

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_글_메시지를_보낼_수_있다()
    {
        $data = $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => '오늘 수업 너무 좋았어요! 감사합니다 🙏'])->assertStatus(200)->json('data');

        $message = Message::query()->sole();
        $this->assertEquals([$this->conversation->id, self::getAccountKey($this->user), MessageType::TEXT, '오늘 수업 너무 좋았어요! 감사합니다 🙏', null], [
            $message->conversation_id, self::getSenderKey($message), $message->type, $message->body, $message->read_at,
        ]);
        $this->assertEquals([$message->id, 1, '이지훈'], [$data['id'], $data['is_mine'], $data['sender']['name']]);

        // 상대(트레이너) 목록의 읽지 않은 수가 1 늘어난다
        $this->assertEquals(1, $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->json('data.0.unread_count'));

        // 대표에게도 보낸다
        $ownerConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->sendMessage($this->user, $ownerConversation, ['type' => MessageType::TEXT, 'body' => 'PT 4회권을 12회권으로 업그레이드 가능한가요?'])->assertStatus(200);
        $this->assertEquals(1, $ownerConversation->messages()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 메시지는_계정마다_정한_시간에_정한_개수까지만_보낼_수_있다()
    {
        $send = fn (User|Trainer|Owner $account, Conversation $conversation) => $this->sendMessage($account, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요']);
        $senders = [
            [$this->user, $this->conversation],
            [$this->kimMinsu, $this->conversation],
            [$this->owner, $this->createOwnerUserConversation($this->leeJihoon)],
        ];

        $this->freezeTime();

        // 회원, 트레이너, 대표를 따로 센다
        foreach ($senders as [$account, $conversation]) {
            for ($count = 0; $count < RouteServiceProvider::MESSAGES_PER_WINDOW; $count++) {
                $send($account, $conversation)->assertStatus(200);
            }

            $send($account, $conversation)->assertStatus(403)->assertJsonPath('message', '메시지를 너무 빠르게 보내고 있어요. 잠시 후 다시 시도해주세요.');
        }

        $this->assertEquals(RouteServiceProvider::MESSAGES_PER_WINDOW * count($senders), Message::query()->count());

        $this->travel(RouteServiceProvider::MESSAGE_WINDOW_SECONDS - 1)->seconds();
        $send($this->user, $this->conversation)->assertStatus(403);
        $this->travel(2)->seconds();
        $send($this->user, $this->conversation)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_글_없이_또는_1000자보다_긴_글을_보낼_수_없다()
    {
        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => '   '])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => str_repeat('가', 1001)])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->assertEquals(0, Message::query()->count());

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => str_repeat('가', 1000)])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_사진_메시지를_보낼_수_있다()
    {
        $data = $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('squat.jpg')])
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals([MessageType::PHOTO, null, null], [$data['type'], $data['body'], $data['attachment_file']]);
        $this->assertNotNull($data['photo_img']['url']);
        $this->assertCount(1, Message::query()->sole()->getMedia('photo_img'));

        // 카메라 사진(Blob)은 파일 이름에 확장자가 없어도 받는다
        $blob = UploadedFile::fake()->createWithContent('blob', UploadedFile::fake()->image('camera.png')->get())->mimeType('image/png');
        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => $blob])->assertStatus(200);

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO])->assertStatus(422)->assertJsonValidationErrors('photo_img');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미지가_아닌_파일을_사진으로_보낼_수_없다()
    {
        foreach ([UploadedFile::fake()->create('page.html', 10, 'text/html'), UploadedFile::fake()->create('icon.svg', 10, 'image/svg+xml')] as $file) {
            $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => $file])->assertStatus(422)->assertJsonValidationErrors('photo_img');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_파일_메시지를_보낼_수_없다()
    {
        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('diet.pdf', 100, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업_안내_카드를_보낼_수_없다()
    {
        foreach (MessageType::getLessonNoticeTypes() as $type) {
            $this->sendMessage($this->user, $this->conversation, ['type' => $type, 'lesson_id' => $this->createCompletedLesson()->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors('type');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_대화가_아니면_메시지를_보낼_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');

        foreach ([$this->createConversation($parkJiyoung, $this->kimMinsu), $this->createOwnerTrainerConversation($this->kimMinsu)] as $conversation) {
            $this->sendMessage($this->user, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_차단한_트레이너에게_메시지를_보낼_수_없다()
    {
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '차단한 트레이너에게는 메시지를 보낼 수 없습니다.');

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기를_차단한_트레이너에게_메시지를_보낼_수_없다()
    {
        // 트레이너가 회원을 차단한 동안에도 두 쪽 모두 보낼 수 없다 (사용자 지시 12-02, 정해야할것 12-D). 차단된 회원에게는 차단했다고 알리지 않는다
        TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '메시지를 보낼 수 없는 트레이너입니다.');

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴한_상대에게_메시지를_보낼_수_없다()
    {
        $send = fn (Conversation $conversation) => $this->sendMessage($this->user, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '대화할 수 없는 상대입니다.');

        // 센터 삭제: 예전에 다닌 선릉점 대화
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungCenterUser, $this->kimMinsu, center: $this->seolleung);
        $this->seolleung->delete();
        $send($seolleungConversation);

        // 대표 탈퇴
        $ownerConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->owner->delete();
        $send($ownerConversation);

        // 트레이너 탈퇴
        $this->kimMinsu->delete();
        $send($this->conversation);

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_내가_보낸_메시지인지를_조회할_수_있다()
    {
        // 회원 이지훈과 트레이너 김민수는 각 표의 1번이라 id 가 같다. 보낸 사람의 종류까지 같아야 내 메시지다
        $this->assertEquals($this->user->id, $this->kimMinsu->id);
        $message = $this->createMessage($this->conversation, $this->user);

        $this->assertEquals(1, $this->getMessages($this->user, $this->conversation)->json('data.0.is_mine'));
        $this->assertEquals(0, $this->getMessages($this->kimMinsu, $this->conversation)->json('data.0.is_mine'));
        $this->assertEquals($message->id, $this->getMessages($this->kimMinsu, $this->conversation)->json('data.0.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_보낸_사람을_조회할_수_있다()
    {
        $this->createMessage($this->conversation, $this->kimMinsu);
        $this->kimMinsu->delete();

        $row = $this->getMessages($this->user, $this->conversation)->assertStatus(200)->json('data.0');
        $sender = $row['sender'];

        // 보낸 사람 종류(sender_type)로 회원, 트레이너, 대표를 나눈다. 계정에는 역할 칸이 없다
        $this->assertEquals([...self::getAccountKey($this->kimMinsu), '김민수'], [$row['sender_type'], $row['sender_id'], $sender['name']]);
        $this->assertEquals($this->kimMinsu->id, $sender['id']);
        $this->assertArrayNotHasKey('role', $sender);
        $this->assertNotNull($sender['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_트레이너는_회원이_보낸_메시지의_계정을_조회할_수_없다()
    {
        // 트레이너에게는 회원 이름만 준다 (정해야할것 00-19, 11-O). 회원 이름은 대화의 center_user 로 그린다
        $this->createMessage($this->conversation, $this->user);
        $this->createMessage($this->conversation, $this->kimMinsu);

        $rows = $this->getMessages($this->kimMinsu, $this->conversation)->assertStatus(200)->json('data');

        $this->assertEquals([...self::getAccountKey($this->kimMinsu), '김민수'], [$rows[0]['sender_type'], $rows[0]['sender_id'], $rows[0]['sender']['name']]);
        $this->assertArrayNotHasKey('sender_type', $rows[1]);
        $this->assertArrayNotHasKey('sender_id', $rows[1]);
        $this->assertArrayNotHasKey('sender', $rows[1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_사진과_첨부_파일을_조회할_수_있다()
    {
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('squat.jpg')])->assertStatus(200);
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('diet.pdf', 100, 'application/pdf')])->assertStatus(200);

        [$file, $photo] = $this->getMessages($this->user, $this->conversation)->assertStatus(200)->json('data');

        // 사진은 경량본(WebP) 주소, 첨부 파일은 원본 주소와 올린 파일 이름이다. 주소의 저장 이름은 무작위다 (UseMedia::addMediaFile)
        $this->assertStringEndsWith('-optimized.webp', $photo['photo_img']['url']);
        $this->assertNull($photo['attachment_file']);
        $this->assertEquals('diet.pdf', $file['attachment_file']['name']);
        $this->assertStringEndsWith('.pdf', $file['attachment_file']['url']);
        $this->assertStringNotContainsString('diet', $file['attachment_file']['url']);
        $this->assertNull($file['photo_img']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_안내_카드의_수업_회차를_조회할_수_있다()
    {
        // 카드 위 "김민수 트레이너 · PT 11회차" (Figma 수업일지 도착 카드 860:22123, 수업 종료 카드 860:22138)
        $lesson = $this->createCompletedLesson(attributes: ['round' => 11]);
        $this->createMessage($this->conversation, $this->kimMinsu, ['type' => MessageType::LESSON_ENDED, 'body' => null, 'lesson_id' => $lesson->id]);
        $this->createMessage($this->conversation, $this->kimMinsu, ['type' => MessageType::JOURNAL_ARRIVED, 'body' => null, 'lesson_id' => $lesson->id]);
        $this->createMessage($this->conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);

        $rows = $this->getMessages($this->user, $this->conversation)->assertStatus(200)->json('data');
        $this->assertEquals(
            [[MessageType::JOURNAL_ARRIVED, $lesson->id, 11], [MessageType::LESSON_ENDED, $lesson->id, 11]],
            [[$rows[1]['type'], $rows[1]['lesson_id'], $rows[1]['lesson_round']], [$rows[2]['type'], $rows[2]['lesson_id'], $rows[2]['lesson_round']]]
        );
        // 수업 안내 카드가 아닌 메시지에는 lesson_round 가 없고, 예전 후기 요청 카드의 review 는 더 내려가지 않는다
        $this->assertArrayNotHasKey('lesson_round', $rows[0]);
        $this->assertArrayNotHasKey('review', $rows[1]);

        // 트레이너도 같은 회차를 받는다
        $this->assertEquals(11, $this->getMessages($this->kimMinsu, $this->conversation)->json('data.2.lesson_round'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터의_대화_목록을_조회할_수_있다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $jungTaeho = $this->createCenterUser($this->gangnam->id, '정태호');
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $jungTaehoConversation = $this->createConversation($jungTaeho, $this->kimMinsu);
        $this->createMessage($jungTaehoConversation, $this->getLinkedUser($jungTaeho), ['body' => '첫 PT였는데 재밌어요. 감사합니다 😊']);
        $this->createMessage($this->conversation, $this->kimMinsu, ['body' => '다음 수업 때 뵙겠습니다!']);
        // 메시지 없이 열기만 한 대화, 다른 센터 대화, 다른 트레이너 대화, 대표와 회원 대화는 빠진다
        $this->createConversation($parkJiyoung, $this->kimMinsu);
        $seolleungConversation = $this->createConversation($this->createCenterUser($this->seolleung->id, '한지원'), $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($seolleungConversation, $this->kimMinsu);
        $leeJiwonConversation = $this->createConversation($parkJiyoung, $leeJiwon);
        $this->createMessage($leeJiwonConversation, $leeJiwon);
        $ownerUserConversation = $this->createOwnerUserConversation($parkJiyoung);
        $this->createMessage($ownerUserConversation, $this->owner);

        $response = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations', ['per_page' => 10])->assertStatus(200)->assertJsonPath('meta.total', 2);

        $this->assertEquals(
            [[$this->conversation->id, '이지훈', '다음 수업 때 뵙겠습니다!', 0], [$jungTaehoConversation->id, '정태호', '첫 PT였는데 재밌어요. 감사합니다 😊', 1]],
            collect($response->json('data'))->map(fn (array $row) => [$row['id'], $row['center_user']['name'], $row['latest_message']['body'], $row['unread_count']])->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표와의_대화도_목록에서_볼_수_있다()
    {
        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->createMessage($ownerConversation, $this->owner, ['body' => '이번 달 일정 확인 부탁드려요.']);

        $row = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->assertStatus(200)->json('data.0');

        $this->assertEquals([$ownerConversation->id, ConversationType::OWNER_TRAINER, '박지훈', null, 1], [$row['id'], $row['type'], $row['owner']['name'], $row['center_user'], $row['unread_count']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원과_대화를_열_수_있다()
    {
        $jungTaeho = $this->createCenterUser($this->gangnam->id, '정태호');
        TrainerUser::query()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $jungTaeho->id, 'source' => TrainerUserSource::CODE]);

        $data = $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/conversations', ['center_user_id' => $jungTaeho->id])->assertStatus(200)->json('data');

        $conversation = Conversation::query()->where('center_user_id', $jungTaeho->id)->sole();
        $this->assertEquals([$this->gangnam->id, ConversationType::USER_TRAINER, $this->kimMinsu->id], [$conversation->center_id, $conversation->type, $conversation->trainer_id]);
        $this->assertEquals([$conversation->id, ['id' => $jungTaeho->id, 'name' => '정태호']], [$data['id'], $data['center_user']]);

        // 있으면 그 대화
        $this->assertEquals($this->conversation->id, $this->json('post', '/api/trainer/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200)->json('data.id'));
        $this->assertEquals(2, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_센터_회원과_대화를_열_수_없다()
    {
        // 김민수는 선릉점에도 소속이지만 지금 센터는 강남점이다
        $seolleungCenterUser = $this->createCenterUser($this->seolleung->id, '한지원');
        $deletedCenterUser = $this->createCenterUser($this->gangnam->id, '박지영');
        $deletedCenterUser->delete();

        foreach ([$seolleungCenterUser->id, $deletedCenterUser->id, 999999] as $centerUserId) {
            $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/conversations', ['center_user_id' => $centerUserId])
                ->assertStatus(403)
                ->assertJsonPath('message', '지금 헬스장의 회원이 아닙니다.');
        }

        $this->assertEquals(1, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_앱에_연동되지_않은_회원과_대화를_열_수_없다()
    {
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'name' => '송예진']);

        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/conversations', ['center_user_id' => $unlinked->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '앱에 연동되지 않은 회원입니다.');

        $this->assertEquals(0, Conversation::query()->where('center_user_id', $unlinked->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대화_상세를_조회할_수_있다()
    {
        $data = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/conversations/{$this->conversation->id}")->assertStatus(200)->json('data');
        $this->assertEquals(['id' => $this->leeJihoon->id, 'name' => '이지훈'], $data['center_user']);
        $this->assertArrayNotHasKey('owner', $data);

        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $data = $this->json('get', "/api/trainer/conversations/{$ownerConversation->id}")->assertStatus(200)->json('data');
        $this->assertEquals('박지훈', $data['owner']['name']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_대화가_아니면_상세를_조회할_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        foreach ([$this->createConversation($this->leeJihoon, $leeJiwon), $this->createOwnerUserConversation($this->leeJihoon), $this->createOwnerTrainerConversation($leeJiwon)] as $conversation) {
            $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/conversations/{$conversation->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_받은_메시지를_읽음으로_바꿀_수_있다()
    {
        $mine = $this->createMessage($this->conversation, $this->kimMinsu);
        $received = $this->createMessage($this->conversation, $this->user);
        $ownerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $fromOwner = $this->createMessage($ownerConversation, $this->owner);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/conversations/{$this->conversation->id}/read")->assertStatus(200);
        $this->json('patch', "/api/trainer/conversations/{$ownerConversation->id}/read")->assertStatus(200);

        $this->assertEquals(['2026-05-12 15:00:00', null, '2026-05-12 15:00:00'], [$received->fresh()->read_at, $mine->fresh()->read_at, $fromOwner->fresh()->read_at]);
        $this->assertEquals([0, 0], collect($this->json('get', '/api/trainer/conversations')->json('data'))->pluck('unread_count')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_대화가_아니면_읽음으로_바꿀_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $conversation = $this->createConversation($this->leeJihoon, $leeJiwon);
        $message = $this->createMessage($conversation, $this->user);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/conversations/{$conversation->id}/read")
            ->assertStatus(403)
            ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        $this->assertNull($message->fresh()->read_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_메시지_목록을_조회할_수_있다()
    {
        $this->createMessage($this->conversation, $this->user, ['body' => '오늘 수업 너무 좋았어요! 감사합니다 🙏']);
        $this->createMessage($this->conversation, $this->kimMinsu, ['type' => MessageType::LESSON_ENDED, 'body' => null, 'lesson_id' => $this->createCompletedLesson()->id]);

        $rows = $this->getMessages($this->kimMinsu, $this->conversation)->assertStatus(200)->assertJsonPath('meta.total', 2)->json('data');

        // 수업 종료 카드는 트레이너앱이 가운데 안내 문구로 그린다
        $this->assertEquals([[MessageType::LESSON_ENDED, 1], [MessageType::TEXT, 0]], collect($rows)->map(fn (array $row) => [$row['type'], $row['is_mine']])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_대화가_아닌_메시지는_조회할_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $conversation = $this->createConversation($this->leeJihoon, $leeJiwon);

        $this->getMessages($this->kimMinsu, $conversation)->assertStatus(403)->assertJsonPath('message', '참여하지 않은 대화입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_글_사진_파일_메시지를_보낼_수_있다()
    {
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::TEXT, 'body' => '다음 수업 때 폼롤러 가져올게요!'])->assertStatus(200);
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('camera.jpg')])->assertStatus(200);
        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('diet.pdf', 100, 'application/pdf')])->assertStatus(200);

        [$text, $photo, $file] = Message::query()->orderBy('id')->get()->all();
        $this->assertEquals([MessageType::TEXT, '다음 수업 때 폼롤러 가져올게요!', self::getAccountKey($this->kimMinsu)], [$text->type, $text->body, self::getSenderKey($text)]);
        $this->assertEquals([MessageType::PHOTO, null, 1, 0], [$photo->type, $photo->body, $photo->getMedia('photo_img')->count(), $photo->getMedia('attachment_file')->count()]);
        $this->assertEquals([MessageType::FILE, null, 0, 'diet.pdf'], [$file->type, $file->body, $file->getMedia('photo_img')->count(), $file->getFirstMedia('attachment_file')->name]);

        // 회원 목록의 읽지 않은 수가 3 이다
        $this->assertEquals(3, $this->actingAs($this->user)->json('get', '/api/conversations')->json('data.0.unread_count'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_스크립트가_도는_파일을_첨부할_수_없다()
    {
        // 첨부는 원본 주소를 그대로 내려주므로 브라우저가 열면 스크립트가 도는 형식은 받지 않는다. 이름만 바꾼 웹 문서도 내용으로 막는다
        // (가짜 파일(UploadedFile::fake)은 이름으로 형식을 정해 실제 업로드처럼 내용으로 형식을 구하는 파일을 만든다)
        $disguisedPath = tempnam(sys_get_temp_dir(), 'message');
        file_put_contents($disguisedPath, '<!DOCTYPE html><html><head><title>guide</title></head><body><script>alert(1)</script></body></html>');
        $files = [
            UploadedFile::fake()->create('guide.html', 10, 'text/html'),
            UploadedFile::fake()->create('icon.svg', 10, 'image/svg+xml'),
            new UploadedFile($disguisedPath, 'guide.txt', null, null, true),
        ];

        foreach ($files as $file) {
            $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => $file])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['attachment_file' => '보낼 수 없는 파일 형식입니다.']);
        }
        unlink($disguisedPath);

        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('attachment_file');
        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이름_가운데에_막힌_확장자_조각이_있어도_마지막_확장자가_괜찮으면_첨부할_수_있다()
    {
        // 저장 이름은 무작위로 짓고(UseMedia) 응답 name 은 올린 이름 그대로다. Spatie 이름 검사(첫 점 뒤 pl, asp 등 조각)에 걸려 500 이 나지 않는다
        foreach (['report.pl.pdf' => 'application/pdf', 'seminar.asp.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] as $name => $mimeType) {
            $attachment = $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create($name, 100, $mimeType)])
                ->assertStatus(200)
                ->json('data.attachment_file');

            $this->assertEquals($name, $attachment['name']);
            $this->assertStringNotContainsString($name, $attachment['url']);
        }

        // 회원 사진도 같다
        $photo = $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('IMG.cgi.jpg')])
            ->assertStatus(200)
            ->json('data.photo_img');
        $this->assertEquals('IMG.cgi.jpg', $photo['name']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_마지막_확장자가_막힌_확장자인_파일을_첨부할_수_없다()
    {
        // Spatie 가 저장을 막는 확장자(pl, cgi, asp, jsp, htaccess 등)가 마지막이면 저장에서 500 이 나지 않게 검증에서 막는다
        foreach (['notes.pl', 'run.cgi', 'page.asp', 'index.jsp', '.htaccess'] as $name) {
            $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create($name, 10)])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['attachment_file' => '보낼 수 없는 파일 형식입니다.']);
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_대화가_아니면_메시지를_보낼_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        foreach ([$this->createConversation($this->leeJihoon, $leeJiwon), $this->createOwnerUserConversation($this->leeJihoon)] as $conversation) {
            $this->sendMessage($this->kimMinsu, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기를_차단한_회원에게_메시지를_보낼_수_없다()
    {
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '메시지를 보낼 수 없는 회원입니다.');

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_차단한_회원에게_메시지를_보낼_수_없다()
    {
        // 차단은 회원 계정으로 남아 같은 회원의 다른 센터 명부 행 대화도 막힌다 (사용자 지시 12-02)
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungCenterUser, $this->kimMinsu, center: $this->seolleung);
        TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);

        foreach ([$this->conversation, $seolleungConversation] as $conversation) {
            $this->sendMessage($this->kimMinsu, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '차단한 회원에게는 메시지를 보낼 수 없습니다.');
        }

        // 다른 트레이너는 그 회원에게 보낼 수 있다
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->sendMessage($leeJiwon, $this->createConversation($this->leeJihoon, $leeJiwon), ['type' => MessageType::TEXT, 'body' => '안녕하세요'])->assertStatus(200);

        $this->assertEquals(1, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_탈퇴하거나_명부에서_지워진_회원에게_메시지를_보낼_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $parkJiyoungConversation = $this->createConversation($parkJiyoung, $this->kimMinsu);
        $parkJiyoung->delete();
        $this->getLinkedUser($this->leeJihoon)->withdraw(null);

        foreach ([$this->conversation, $parkJiyoungConversation] as $conversation) {
            $this->sendMessage($this->kimMinsu, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '대화할 수 없는 상대입니다.');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_대화_API를_쓸_수_없다()
    {
        // 회원 토큰(api 가드)은 트레이너 API 의 trainer 가드에서 통하지 않아 401 이다
        $this->actingAs($this->user)->json('get', '/api/trainer/conversations')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원과_대화를_열_수_있다()
    {
        $data = $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200)->json('data');

        $conversation = Conversation::query()->where('type', ConversationType::OWNER_USER)->sole();
        $this->assertEquals([$this->gangnam->id, $this->leeJihoon->id, null], [$conversation->center_id, $conversation->center_user_id, $conversation->trainer_id]);
        $this->assertEquals([$conversation->id, '이지훈'], [$data['id'], $data['center_user']['name']]);
        // 대표 경로에는 회원 연락처가 간다
        $this->assertEquals($this->leeJihoon->contact, $data['center_user']['contact']);

        $this->assertEquals($conversation->id, $this->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200)->json('data.id'));
        $this->assertEquals(1, Conversation::query()->where('type', ConversationType::OWNER_USER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원과_대화를_열_때_명부_행을_센터_행보다_먼저_잡는다()
    {
        // 잠그는 순서는 명부 행, 센터다 (00 공통 규칙). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->leeJihoon, $this->gangnam], [Conversation::class]);

        $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200);

        $this->assertEquals(['CenterUser', 'Center', 'new Conversation'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너와_대화를_열_수_있다()
    {
        // 휴직, 퇴사 트레이너도 트레이너 표에 있어 연다
        $onLeave = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resigned = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);

        foreach ([$this->kimMinsu, $onLeave, $resigned] as $trainer) {
            $data = $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['trainer_id' => $trainer->id])->assertStatus(200)->json('data');

            $conversation = Conversation::query()->findOrFail($data['id']);
            $this->assertEquals([ConversationType::OWNER_TRAINER, null, $trainer->id], [$conversation->type, $conversation->center_user_id, $conversation->trainer_id]);
            $this->assertEquals($trainer->name, $data['trainer']['name']);
        }

        $this->assertEquals($data['id'], $this->json('post', '/api/owner/conversations', ['trainer_id' => $resigned->id])->json('data.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원과_트레이너를_같이_보내거나_둘_다_빼면_대화를_열_수_없다()
    {
        $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('center_user_id');
        $this->json('post', '/api/owner/conversations', [])->assertStatus(422)->assertJsonValidationErrors(['center_user_id', 'trainer_id']);

        $this->assertEquals(1, Conversation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원과_대화를_열_수_없다()
    {
        // 다른 대표의 센터 회원, 내 다른 지점(지금 센터가 아닌 역삼점) 회원
        $yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점', 'owner_id' => $this->owner->id]);

        foreach ([$this->createCenterUser($this->seolleung->id, '한지원'), $this->createCenterUser($yeoksam->id, '임수아')] as $centerUser) {
            $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $centerUser->id])
                ->assertStatus(403)
                ->assertJsonPath('message', '지금 헬스장의 회원이 아닙니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_앱에_연동되지_않은_회원과_대화를_열_수_없다()
    {
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'name' => '송예진']);

        $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $unlinked->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '앱에 연동되지 않은 회원입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터에_소속되지_않은_트레이너와_대화를_열_수_없다()
    {
        $otherCenterTrainer = $this->createTrainer('이지원', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        // 어느 센터에도 소속되지 않은 트레이너, 다른 센터 소속으로 탈퇴한 트레이너 (trainer_id 는 트레이너 표의 id 라 회원 id 는 따로 볼 것이 없다)
        // 지금 센터 소속으로 탈퇴한 트레이너는 지난 대화를 보게 연다 (대표는_탈퇴한_트레이너와의_대화도_열지만_메시지는_보낼_수_없다)
        $unaffiliatedTrainer = Trainer::factory()->create();
        $otherCenterWithdrawnTrainer = $this->createTrainer('조현우', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $otherCenterWithdrawnTrainer->delete();

        foreach ([$otherCenterTrainer->id, $unaffiliatedTrainer->id, $otherCenterWithdrawnTrainer->id, 999999] as $trainerId) {
            $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['trainer_id' => $trainerId])
                ->assertStatus(403)
                ->assertJsonPath('message', '지금 헬스장의 트레이너가 아닙니다.');
        }

        $this->assertEquals(0, Conversation::query()->where('type', ConversationType::OWNER_TRAINER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_탈퇴한_트레이너와의_대화도_열지만_메시지는_보낼_수_없다()
    {
        // 앱을 탈퇴한 트레이너도 소속 행이 남아 트레이너 표에 있어, 대표 웹 대화 패널에서 지난 대화를 보고 입력칸은 막는다 (사용자 지시 12-11)
        $withdrawnTrainer = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawnTrainer->delete();

        $data = $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['trainer_id' => $withdrawnTrainer->id])->assertStatus(200)->json('data');

        $conversation = Conversation::query()->findOrFail($data['id']);
        $this->assertEquals([ConversationType::OWNER_TRAINER, null, $withdrawnTrainer->id], [$conversation->type, $conversation->center_user_id, $conversation->trainer_id]);
        // 패널은 트레이너 탈퇴 여부로 입력칸을 막는다
        $this->assertNotNull($data['trainer']['deleted_at']);

        $this->sendMessage($this->owner, $conversation, ['type' => MessageType::TEXT, 'body' => '이번 주 일정 확인 부탁드려요'])
            ->assertStatus(403)
            ->assertJsonPath('message', '대화할 수 없는 상대입니다.');
        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_연_회원_대화에는_회원_탈퇴_여부가_간다()
    {
        // 대표 웹 회원 메시지 패널은 앱을 탈퇴한 회원이면 지난 대화만 보여주고 입력칸을 막는다 (사용자 지시 12-11)
        $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])
            ->assertStatus(200)
            ->assertJsonStructure(['data' => ['center_user' => ['user' => ['deleted_at']]]])
            ->assertJsonPath('data.center_user.user.deleted_at', null);

        $this->getLinkedUser($this->leeJihoon)->withdraw(null);

        $this->assertNotNull($this->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200)->json('data.center_user.user.deleted_at'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_메시지_목록을_조회할_수_있다()
    {
        $userConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->createMessage($userConversation, $this->user, ['body' => '안녕하세요! PT 4회권을 12회권으로 업그레이드 가능한가요?']);
        $this->createMessage($userConversation, $this->owner, ['body' => '안녕하세요 박서연님! 네, 차액만 결제하시면 바로 전환 가능합니다 😊']);

        $rows = $this->getMessages($this->owner, $userConversation)->assertStatus(200)->json('data');

        // 보낸 사람 "박지훈 대표" 는 sender 의 이름과 역할로 그린다
        $this->assertEquals([['박지훈', 'owner', 1], ['이지훈', 'user', 0]], collect($rows)->map(fn (array $row) => [$row['sender']['name'], $row['sender_type'], $row['is_mine']])->all());

        // 트레이너와 주고받은 메시지가 없으면 빈 목록이다
        $trainerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $this->getMessages($this->owner, $trainerConversation)->assertStatus(200)->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_대화가_아니면_메시지를_조회할_수_없다()
    {
        $yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점', 'owner_id' => $this->owner->id]);
        $conversations = [
            $this->createConversation($this->createCenterUser($this->seolleung->id, '한지원'), null, ConversationType::OWNER_USER, $this->seolleung),
            $this->createConversation($this->createCenterUser($yeoksam->id, '임수아'), null, ConversationType::OWNER_USER, $yeoksam),
            $this->conversation,
        ];

        foreach ($conversations as $conversation) {
            $this->getMessages($this->owner, $conversation)->assertStatus(403)->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_글과_파일_메시지를_보낼_수_있다()
    {
        $conversation = $this->createOwnerUserConversation($this->leeJihoon);

        // 빠른 답장도 글로 보낸다
        $this->sendMessage($this->owner, $conversation, ['type' => MessageType::TEXT, 'body' => '결제 안내드릴게요'])->assertStatus(200)->assertJsonPath('data.sender.name', '박지훈');
        $this->sendMessage($this->owner, $conversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('price.pdf', 100, 'application/pdf')])->assertStatus(200);

        [$text, $file] = $conversation->messages()->orderBy('id')->get()->all();
        $this->assertEquals([self::getAccountKey($this->owner), '결제 안내드릴게요'], [self::getSenderKey($text), $text->body]);
        $this->assertEquals('price.pdf', $file->getFirstMedia('attachment_file')->name);

        // 회원 쪽 목록의 읽지 않은 수가 늘어난다
        $this->assertEquals(2, $this->actingAs($this->user)->json('get', '/api/conversations')->json('data.0.unread_count'));

        // 대표 패널에는 사진 버튼이 없다
        $this->sendMessage($this->owner, $conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('photo.jpg')])->assertStatus(422)->assertJsonValidationErrors('type');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_대화가_아니면_메시지를_보낼_수_없다()
    {
        $conversations = [
            $this->createConversation($this->createCenterUser($this->seolleung->id, '한지원'), null, ConversationType::OWNER_USER, $this->seolleung),
            $this->conversation,
        ];

        foreach ($conversations as $conversation) {
            $this->sendMessage($this->owner, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '참여하지 않은 대화입니다.');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_탈퇴하거나_명부에서_지워진_회원에게_메시지를_보낼_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $parkJiyoungConversation = $this->createOwnerUserConversation($parkJiyoung);
        $parkJiyoung->delete();
        $leeJihoonConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $this->getLinkedUser($this->leeJihoon)->withdraw(null);

        foreach ([$leeJihoonConversation, $parkJiyoungConversation] as $conversation) {
            $this->sendMessage($this->owner, $conversation, ['type' => MessageType::TEXT, 'body' => '안녕하세요'])
                ->assertStatus(403)
                ->assertJsonPath('message', '대화할 수 없는 상대입니다.');
        }

        $this->assertEquals(0, Message::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_담당_트레이너를_조회할_수_있다()
    {
        // 회원 메시지 패널 부제 "담당 트레이너 · 김민수" 는 지금 PT 이용권의 트레이너다
        PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'name' => '여름맞이 특가 PT 30회권', 'lesson_count' => 30]);
        $noTicketCenterUser = $this->createCenterUser($this->gangnam->id, '박지영');

        $ptTicket = $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['center_user_id' => $this->leeJihoon->id])->assertStatus(200)->json('data.center_user.pt_ticket');
        $this->assertEquals(['여름맞이 특가 PT 30회권', 30, $this->kimMinsu->id, '김민수'], [$ptTicket['name'], $ptTicket['remaining_count'], $ptTicket['trainer']['id'], $ptTicket['trainer']['name']]);

        $this->assertNull($this->json('post', '/api/owner/conversations', ['center_user_id' => $noTicketCenterUser->id])->assertStatus(200)->json('data.center_user.pt_ticket'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_대화_API를_쓸_수_없다()
    {
        // 트레이너 토큰(trainer 가드)은 대표 API 의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('post', '/api/owner/conversations', ['trainer_id' => $this->kimMinsu->id])
            ->assertStatus(401);

        $this->assertEquals(0, Conversation::query()->where('type', ConversationType::OWNER_TRAINER)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_차단한_트레이너의_수업_안내_카드도_들어간다()
    {
        // 수업 안내 카드는 수업에서 생기는 안내라 차단과 상관없다 (정해야할것 12-D)
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        $lesson = $this->createCompletedLesson();

        Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);
        Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED);

        $this->assertEquals([MessageType::LESSON_ENDED, MessageType::JOURNAL_ARRIVED], $this->conversation->messages()->orderBy('id')->pluck('type')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_차단한_회원의_수업이_끝나도_수업_종료_카드는_들어간다()
    {
        // 트레이너가 한 차단도 회원이 한 차단과 같이 수업 안내 카드는 막지 않는다 (정해야할것 12-D)
        TrainerBlock::factory()->create(['trainer_id' => $this->kimMinsu->id, 'user_id' => $this->user->id]);

        Conversation::sendLessonNotice($this->createCompletedLesson(), MessageType::LESSON_ENDED);

        $this->assertEquals(MessageType::LESSON_ENDED, $this->conversation->messages()->sole()->type);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_차단한_트레이너의_수업_안내_카드도_알림과_푸시로_받는다()
    {
        // 수업 안내 카드는 차단과 상관없이 들어가고 메시지 푸시 대신 수업 종료, 수업일지 도착 알림이 간다 (정해야할것 12-I). 누르면 그 대화로 간다
        $pushToken = $this->createPushToken($this->user);
        Block::factory()->create(['user_id' => $this->user->id, 'trainer_id' => $this->kimMinsu->id]);
        $lesson = $this->createCompletedLesson();

        Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals(['PT 수업이 끝났어요', '김민수 트레이너와의 수업은 어땠나요?', "/messages/{$this->conversation->id}"], [$push['notification']['title'], $push['notification']['body'], $push['data']['url']]);

        Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED);
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals(['수업일지가 도착했어요', '김민수 트레이너가 수업일지를 보냈어요.', "/messages/{$this->conversation->id}"], [$push['notification']['title'], $push['notification']['body'], $push['data']['url']]);

        // 알림 목록에도 같은 문구로 남고 메시지 알림(MESSAGE_RECEIVED)은 가지 않는다
        $this->assertEquals(
            [[NotificationType::LESSON_ENDED, 'PT 수업이 끝났어요'], [NotificationType::JOURNAL_WRITTEN, '수업일지가 도착했어요']],
            Notification::query()->orderBy('id')->get()->map(fn (Notification $notification) => [$notification->type, $notification->title])->all()
        );
        Http::assertSentCount(2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_수업의_수업_안내_카드는_종류마다_한_번만_들어간다()
    {
        $lesson = $this->createCompletedLesson();

        $this->assertNotNull(Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED));
        $this->assertNull(Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED));
        $this->assertNotNull(Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED));
        $this->assertNull(Conversation::sendLessonNotice($lesson, MessageType::JOURNAL_ARRIVED));

        $this->assertEquals(2, $this->conversation->messages()->count());
        $this->assertEquals(2, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예전_센터_대화에도_메시지를_보낼_수_있다()
    {
        // 목록은 지금 센터 대화만 보여 주지만, 참여한 대화이고 상대와 센터가 남아 있으면 예전 센터 대화에도 보낸다 (정해야할것 12-J)
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $seolleungConversation = $this->createConversation($seolleungCenterUser, $this->kimMinsu, center: $this->seolleung);

        $this->sendMessage($this->user, $seolleungConversation, ['type' => MessageType::TEXT, 'body' => '선릉점에서 다니던 회원이에요'])->assertStatus(200);

        $this->assertEquals(1, $seolleungConversation->messages()->count());
        $this->assertEquals(0, $this->json('get', '/api/conversations')->assertStatus(200)->json('meta.total'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 퇴사한_트레이너는_지난_대화를_보거나_보낼_수_없고_회원은_보기만_한다()
    {
        $centerTrainer = fn () => $this->kimMinsu->centerTrainers()->where('center_id', $this->gangnam->id);
        $body = ['type' => MessageType::TEXT, 'body' => '안녕하세요'];
        $this->sendMessage($this->kimMinsu, $this->conversation, $body)->assertStatus(200);

        $centerTrainer()->update(['status' => CenterTrainerStatus::RESIGNED]);

        $this->getMessages($this->kimMinsu, $this->conversation)->assertStatus(403);
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/conversations/{$this->conversation->id}")->assertStatus(403);
        $this->sendMessage($this->kimMinsu, $this->conversation, $body)->assertStatus(403);
        $this->getMessages($this->user, $this->conversation)->assertStatus(200)->assertJsonCount(1, 'data');
        $this->actingAs($this->user)->json('get', "/api/conversations/{$this->conversation->id}")->assertJsonPath('data.is_trainer_resigned', 1);
        $this->sendMessage($this->user, $this->conversation, $body)->assertStatus(403)->assertJsonPath('message', '퇴사한 트레이너에게는 메시지를 보낼 수 없습니다.');

        // 소속 행이 지워져도 같다
        $centerTrainer()->delete();
        $this->sendMessage($this->user, $this->conversation, $body)->assertStatus(403);
        $this->getMessages($this->kimMinsu, $this->conversation)->assertStatus(403);
        $this->assertEquals(1, $this->conversation->messages()->count());

        // 다시 입사하면 풀린다
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id, 'status' => CenterTrainerStatus::ACTIVE]);
        $this->getMessages($this->kimMinsu, $this->conversation)->assertStatus(200);
        $this->sendMessage($this->user, $this->conversation, $body)->assertStatus(200);
        $this->actingAs($this->user)->json('get', "/api/conversations/{$this->conversation->id}")->assertJsonPath('data.is_trainer_resigned', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 퇴사한_지점의_대화는_트레이너_목록에_나오지_않는다()
    {
        $other = $this->createCenterUser($this->seolleung->id, '한지원');
        $seolleungConversation = $this->createConversation($other, $this->kimMinsu, center: $this->seolleung);
        $this->createMessage($this->conversation, $this->user);
        $this->createMessage($seolleungConversation, $other->user);
        $this->kimMinsu->centerTrainers()->where('center_id', $this->gangnam->id)->update(['status' => CenterTrainerStatus::RESIGNED]);

        // 지금 헬스장이 퇴사한 지점이면 목록을 주지 않는다
        $this->kimMinsu->update(['center_id' => $this->gangnam->id]);
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/conversations')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->actingAs($this->kimMinsu->fresh())->json('get', '/api/trainer/conversations')->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $seolleungConversation->id)
            ->assertJsonPath('data.0.unread_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_보낸_메시지는_회원에게_푸시로_간다()
    {
        $pushToken = $this->createPushToken($this->user);

        $this->sendMessage($this->kimMinsu, $this->conversation, ['type' => MessageType::TEXT, 'body' => '다음 수업 때 뵙겠습니다!'])->assertStatus(200);

        // 메시지는 알림 목록에 남기지 않고 푸시로만 보낸다 (정해야할것 15-F5)
        $this->assertEquals(0, Notification::query()->count());
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals([['body' => Message::PUSH_MESSAGE], "/messages/{$this->conversation->id}"], [$push['notification'], $push['data']['url']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_보낸_사진은_트레이너에게_푸시로_간다()
    {
        $pushToken = $this->createPushToken($this->kimMinsu);

        $this->sendMessage($this->user, $this->conversation, ['type' => MessageType::PHOTO, 'photo_img' => UploadedFile::fake()->image('squat.jpg')])->assertStatus(200);

        // 제목은 명부의 회원 이름이다
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals([['body' => Message::PUSH_MESSAGE], "/trainer/messages/{$this->conversation->id}"], [$push['notification'], $push['data']['url']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_보낸_메시지도_이름_없이_푸시가_간다()
    {
        $userToken = $this->createPushToken($this->user);
        $trainerToken = $this->createPushToken($this->kimMinsu);
        $userConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $trainerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);

        $this->sendMessage($this->owner, $userConversation, ['type' => MessageType::TEXT, 'body' => '방문 감사합니다 🙏'])->assertStatus(200);
        $this->sendMessage($this->owner, $trainerConversation, ['type' => MessageType::FILE, 'attachment_file' => UploadedFile::fake()->create('schedule.pdf', 100, 'application/pdf')])->assertStatus(200);

        $sent = $this->getSentMessages();
        $this->assertEquals([['body' => Message::PUSH_MESSAGE], "/messages/{$userConversation->id}"], [$sent[$userToken->token]['notification'], $sent[$userToken->token]['data']['url']]);
        $this->assertEquals([['body' => Message::PUSH_MESSAGE], "/trainer/messages/{$trainerConversation->id}"], [$sent[$trainerToken->token]['notification'], $sent[$trainerToken->token]['data']['url']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표에게_보낸_메시지는_푸시를_만들지_않는다()
    {
        // 대표 웹에는 메시지를 받는 화면이 없다. 대표 계정에 기기 토큰이 있어도 보내지 않는다
        $this->createPushToken($this->owner);

        $this->sendMessage($this->user, $this->createOwnerUserConversation($this->leeJihoon), ['type' => MessageType::TEXT, 'body' => '이번 주말에 방문해서 결제할게요!'])->assertStatus(200);
        $this->sendMessage($this->kimMinsu, $this->createOwnerTrainerConversation($this->kimMinsu), ['type' => MessageType::TEXT, 'body' => '확인했습니다.'])->assertStatus(200);

        Http::assertNothingSent();
        $this->assertEquals(0, Notification::query()->count());
    }

    private function saveSatisfaction(Lesson $lesson, array $data)
    {
        return $this->actingAs($this->user)->json('patch', "/api/lessons/{$lesson->id}/satisfaction", ['satisfaction' => LessonSatisfaction::LIKE, ...$data]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝난_수업의_후기를_등록할_수_있다()
    {
        $pushToken = $this->createPushToken($this->kimMinsu);
        $lesson = $this->createCompletedLesson(attributes: ['round' => 8]);
        $content = '무릎 통증 잡아주시면서 스쿼트 자세를 교정해주셨어요. 디테일한 코칭 최고입니다.';

        $data = $this->saveSatisfaction($lesson, ['review' => $content])->assertStatus(200)->json('data');

        $review = Review::query()->sole();
        $this->assertEquals([$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, $lesson->id, $content, null, 0], [
            $review->center_id, $review->center_user_id, $review->trainer_id, $review->lesson_id, $review->content, $review->reply, $review->is_private,
        ]);
        $this->assertEquals([$review->id, $content, LessonSatisfaction::LIKE], [$data['review']['id'], $data['review']['content'], $data['lesson']['satisfaction']]);

        // 트레이너 리뷰 목록에 생기고 트레이너에게 후기 알림이 간다
        $this->assertEquals([$review->id], collect($this->actingAs($this->kimMinsu)->json('get', '/api/trainer/reviews')->json('data'))->pluck('id')->all());
        $notification = Notification::query()->sole();
        $this->assertEquals([NotificationType::REVIEW_CREATED, self::getAccountKey($this->kimMinsu), '이지훈', '후기를 남겼어요', $review->getMorphClass(), $review->id], [
            $notification->type, [$notification->account_type, $notification->account_id], $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id,
        ]);
        $this->assertEquals('/trainer/mypage/reviews', $this->getSentMessages()[$pushToken->token]['data']['url']);
        $this->json('get', '/api/trainer/notifications')->assertStatus(200)->assertJsonPath('data.0.url', '/trainer/mypage/reviews');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_후기를_500자보다_길게_쓰거나_글이_아닌_값으로_보낼_수_없다()
    {
        $lesson = $this->createCompletedLesson();

        $this->saveSatisfaction($lesson, ['review' => str_repeat('가', 501)])->assertStatus(422)->assertJsonValidationErrors('review');
        $this->saveSatisfaction($lesson, ['review' => 0])->assertStatus(422)->assertJsonValidationErrors('review');
        $this->saveSatisfaction($lesson, ['review' => ['좋았어요']])->assertStatus(422)->assertJsonValidationErrors('review');

        $this->assertEquals([0, null], [Review::query()->count(), $lesson->fresh()->satisfaction]);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_수업이_아니면_후기를_등록할_수_없다()
    {
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $lesson = $this->createCompletedLesson($parkJiyoung);

        $this->saveSatisfaction($lesson, ['review' => '좋았어요'])
            ->assertStatus(403)
            ->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);
        $this->json('patch', '/api/lessons/999999/satisfaction', ['satisfaction' => LessonSatisfaction::LIKE, 'review' => '좋았어요'])->assertStatus(404);

        $this->assertEquals([0, null], [Review::query()->count(), $lesson->fresh()->satisfaction]);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝나지_않은_수업의_후기를_등록할_수_없다()
    {
        foreach ([LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS, LessonStatus::CANCELED] as $status) {
            $lesson = $this->createCompletedLesson(attributes: ['status' => $status]);

            $this->saveSatisfaction($lesson, ['review' => '좋았어요'])
                ->assertStatus(403)
                ->assertJsonPath('message', Lesson::NOT_COMPLETED_SATISFACTION_MESSAGE);
            $this->assertNull($lesson->fresh()->satisfaction, $status);
        }

        $this->assertEquals(0, Review::query()->count());
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_후기를_등록할_때_트레이너와_명부_행을_먼저_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 수업, 센터다 (수업 종료와 같다). 후기를 넣을 때 외래 키 검사가 센터, 명부, 트레이너 행을 잡기 전에 트레이너와 명부 행을 잡는다.
        // 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lesson = $this->createCompletedLesson();
        $lockOrder = $this->recordLockOrder([$lesson, $this->kimMinsu, $this->leeJihoon], [Review::class]);

        $this->saveSatisfaction($lesson, ['review' => '좋았어요'])->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'Lesson', 'new Review'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_같은_수업에_후기를_다시_보내면_새로_만들지_않고_글을_고친다()
    {
        // 동시에 두 번 누르는 경우는 수업 행 잠금과 reviews.lesson_id unique 로 막는다. 테스트 DB 가 SQLite 라 재현되지 않아 MySQL 에서 두 요청을 동시에 보내 확인한다
        $lesson = $this->createCompletedLesson();

        $this->saveSatisfaction($lesson, ['review' => '좋았어요'])->assertStatus(200);
        $reviewId = Review::query()->sole()->id;
        $this->saveSatisfaction($lesson, ['review' => '한 번 더'])->assertStatus(200)->assertJsonPath('data.review.id', $reviewId);

        $this->assertEquals([$reviewId, '한 번 더'], [Review::query()->sole()->id, Review::query()->sole()->content]);
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::REVIEW_CREATED)->count());
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_퇴사한_트레이너에게_메시지를_보낼_수_없고_지난_대화는_본다()
    {
        $conversation = $this->createOwnerTrainerConversation($this->kimMinsu);
        $body = ['type' => MessageType::TEXT, 'body' => '안녕하세요'];
        $centerTrainer = fn () => CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id);

        // 휴직은 근무 중이라 보낸다
        $centerTrainer()->update(['status' => CenterTrainerStatus::ON_LEAVE]);
        $this->sendMessage($this->owner, $conversation, $body)->assertStatus(200);

        $centerTrainer()->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->sendMessage($this->owner, $conversation, $body)
            ->assertStatus(403)
            ->assertJsonPath('message', '퇴사한 트레이너에게는 메시지를 보낼 수 없습니다.');
        $this->actingAs($this->owner)->json('post', '/api/owner/conversations', ['trainer_id' => $this->kimMinsu->id])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $conversation->id);
        $this->getMessages($this->owner, $conversation)->assertStatus(200)->assertJsonCount(1, 'data');

        // 소속 행이 지워져도 보내지 않는다
        $centerTrainer()->delete();
        $this->sendMessage($this->owner, $conversation, $body)->assertStatus(403);

        $this->assertEquals(1, Message::query()->count());
    }
}
