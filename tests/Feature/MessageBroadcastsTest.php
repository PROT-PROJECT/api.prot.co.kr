<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\Message;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 12 메시지의 실시간 알림 (정해야할것 12-B, App\Events\MessageSent, routes/channels.php)
 * 메시지를 저장하면 커밋된 뒤 참여한 계정의 채널(회원 users, 트레이너 trainers, 대표 owners)로 알리고,
 * 가드마다 둔 broadcasting/auth 는 내 계정 채널만 허락한다.
 * 보내는 쪽은 웹소켓 서버(Reverb) 대신 받은 알림을 모아 두는 broadcaster 로 보고(fakeBroadcaster), 채널 인증은 Reverb broadcaster 의 서명으로 본다(useReverb)
 */
class MessageBroadcastsTest extends BaseTestCase
{
    use CreatesConversations;

    // 앱이 웹소켓에 붙으면 받는 연결 id (Pusher 형식)
    private const SOCKET_ID = '1234.5678';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
        $this->fakeFcm();
    }

    // 받은 알림을 모아 두는 broadcaster 를 기본으로 쓴다. $failure 를 주면 보낼 때 그 예외를 던진다 (웹소켓 서버가 멈춘 상황)
    private function fakeBroadcaster(?BroadcastException $failure = null): Broadcaster
    {
        $broadcaster = new class($failure) extends Broadcaster {
            public array $broadcasts = [];

            public function __construct(private ?BroadcastException $failure)
            {
            }

            public function auth($request)
            {
            }

            public function validAuthenticationResponse($request, $result)
            {
            }

            public function broadcast(array $channels, $event, array $payload = [])
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                $this->broadcasts[] = ['channels' => array_map('strval', $channels), 'event' => $event, 'payload' => $payload];
            }
        };

        Broadcast::extend('fake', fn () => $broadcaster);
        config(['broadcasting.default' => 'fake', 'broadcasting.connections.fake' => ['driver' => 'fake']]);

        return $broadcaster;
    }

    // 채널 인증을 Reverb broadcaster(Pusher 서명)로 받는다. 인증은 웹소켓 서버에 가지 않고 서명만 만든다
    // 채널은 앱이 뜰 때 그때의 기본 broadcaster(테스트는 null)에 등록돼서, 바꾼 broadcaster 에 다시 등록한다
    private function useReverb(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8080,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);

        require base_path('routes/channels.php');
    }

    // 계정의 앱이 채널 인증을 받는다 (회원 /api, 트레이너 /api/trainer, 대표 /api/owner 의 broadcasting/auth)
    private function authorizeChannel(User|Trainer|Owner $account, string $channelName)
    {
        return $this->actingAs($account)->json('post', self::getPathPrefix($account) . '/broadcasting/auth', ['socket_id' => self::SOCKET_ID, 'channel_name' => "private-{$channelName}"]);
    }

    // 채널 인증이 돌려주는 서명. 앱은 이 값으로 그 채널에 붙는다
    private static function getChannelSignature(string $channelName): string
    {
        return 'test-key:' . hash_hmac('sha256', self::SOCKET_ID . ":private-{$channelName}", 'test-secret');
    }

    private function sendText(User|Trainer|Owner $account, Conversation $conversation, string $body)
    {
        return $this->actingAs($account)->json('post', self::getPathPrefix($account) . "/conversations/{$conversation->id}/messages", ['type' => MessageType::TEXT, 'body' => $body]);
    }

    // ─────────────────────────────────────────────────────────────
    // 새 메시지 알림
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너_대화의_새_메시지는_두_사람의_계정_채널로_알린다()
    {
        $broadcaster = $this->fakeBroadcaster();
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        $this->sendText($this->user, $conversation, '오늘 수업 너무 좋았어요! 감사합니다 🙏')->assertStatus(200);

        // 메시지 내용은 싣지 않고 대화와 메시지 id 만 보낸다. 받은 화면이 메시지 API 로 다시 받는다
        $message = Message::query()->sole();
        $this->assertEquals([[
            'channels' => ["private-users.{$this->user->id}", "private-trainers.{$this->kimMinsu->id}"],
            'event' => 'message.sent',
            'payload' => ['conversation_id' => $conversation->id, 'message_id' => $message->id, 'socket' => null],
        ]], $broadcaster->broadcasts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표와의_대화는_대표_계정_채널로도_알린다()
    {
        $broadcaster = $this->fakeBroadcaster();
        $userConversation = $this->createOwnerUserConversation($this->leeJihoon);
        $trainerConversation = $this->createOwnerTrainerConversation($this->kimMinsu);

        $this->sendText($this->owner, $userConversation, '이번 주 일요일은 휴관입니다.')->assertStatus(200);
        $this->sendText($this->kimMinsu, $trainerConversation, '다음 주 근무표 확인했습니다.')->assertStatus(200);

        $this->assertEquals([
            ["private-users.{$this->user->id}", "private-owners.{$this->owner->id}"],
            ["private-trainers.{$this->kimMinsu->id}", "private-owners.{$this->owner->id}"],
        ], collect($broadcaster->broadcasts)->pluck('channels')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 수업_안내_카드도_알린다()
    {
        $broadcaster = $this->fakeBroadcaster();
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id]);
        $lesson = Lesson::factory()->for($ptTicket)->completed()->create();

        $message = Conversation::sendLessonNotice($lesson, MessageType::LESSON_ENDED);

        $this->assertEquals([[
            'channels' => ["private-users.{$this->user->id}", "private-trainers.{$this->kimMinsu->id}"],
            'event' => 'message.sent',
            'payload' => ['conversation_id' => $message->conversation_id, 'message_id' => $message->id, 'socket' => null],
        ]], $broadcaster->broadcasts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 메시지_저장이_롤백되면_알리지_않는다()
    {
        $broadcaster = $this->fakeBroadcaster();
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        try {
            DB::transaction(function () use ($conversation) {
                $conversation->sendMessage($this->user, ['type' => MessageType::TEXT, 'body' => '오늘 수업 너무 좋았어요!']);

                throw new RuntimeException('메시지를 저장한 뒤 같은 트랜잭션의 다른 작업이 실패했습니다.');
            });
        } catch (RuntimeException) {
        }

        $this->assertEquals(0, Message::query()->count());
        $this->assertEquals([], $broadcaster->broadcasts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 웹소켓_서버에_보내지_못해도_메시지는_저장되고_오류는_로그에_남긴다()
    {
        Exceptions::fake();
        $this->fakeBroadcaster(new BroadcastException('웹소켓 서버에 연결하지 못했습니다.'));
        $conversation = $this->createConversation($this->leeJihoon, $this->kimMinsu);

        // 실패로 돌려주면 화면이 다시 보내 같은 메시지가 두 번 저장된다
        $data = $this->sendText($this->user, $conversation, '오늘 수업 너무 좋았어요!')->assertStatus(200)->json('data');

        $this->assertEquals(Message::query()->sole()->id, $data['id']);
        Exceptions::assertReported(fn (BroadcastException $exception) => $exception->getMessage() === '웹소켓 서버에 연결하지 못했습니다.');
    }

    // ─────────────────────────────────────────────────────────────
    // 채널 인증
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_트레이너_대표는_내_계정_채널을_들을_수_있다()
    {
        $this->useReverb();

        $this->authorizeChannel($this->user, "users.{$this->user->id}")
            ->assertStatus(200)->assertJsonPath('auth', self::getChannelSignature("users.{$this->user->id}"));
        $this->authorizeChannel($this->kimMinsu, "trainers.{$this->kimMinsu->id}")
            ->assertStatus(200)->assertJsonPath('auth', self::getChannelSignature("trainers.{$this->kimMinsu->id}"));
        $this->authorizeChannel($this->owner, "owners.{$this->owner->id}")
            ->assertStatus(200)->assertJsonPath('auth', self::getChannelSignature("owners.{$this->owner->id}"));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_계정의_채널은_들을_수_없다()
    {
        $this->useReverb();
        $choiSeoyeon = $this->createTrainer('최서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $otherOwner = Owner::factory()->create();

        // 같은 종류의 다른 계정
        $this->authorizeChannel($this->user, "users.{$this->other->id}")->assertStatus(403)->assertJsonMissingPath('auth');
        $this->authorizeChannel($this->kimMinsu, "trainers.{$choiSeoyeon->id}")->assertStatus(403)->assertJsonMissingPath('auth');
        $this->authorizeChannel($this->owner, "owners.{$otherOwner->id}")->assertStatus(403)->assertJsonMissingPath('auth');

        // id 가 내 id 여도 다른 종류 계정의 채널은 듣지 못한다
        $this->authorizeChannel($this->user, "trainers.{$this->user->id}")->assertStatus(403)->assertJsonMissingPath('auth');
        $this->authorizeChannel($this->kimMinsu, "owners.{$this->kimMinsu->id}")->assertStatus(403)->assertJsonMissingPath('auth');

        // 숫자가 아닌 id 와 없는 채널은 오류 없이 거절한다
        $this->authorizeChannel($this->user, 'users.abc')->assertStatus(403)->assertJsonMissingPath('auth');
        $this->authorizeChannel($this->user, 'conversations.1')->assertStatus(403)->assertJsonMissingPath('auth');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인하지_않으면_채널_인증을_받을_수_없다()
    {
        $this->useReverb();
        $this->logout();

        $this->json('post', '/api/broadcasting/auth', ['socket_id' => self::SOCKET_ID, 'channel_name' => "private-users.{$this->user->id}"])
            ->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
