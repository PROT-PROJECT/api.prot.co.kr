<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/*
 * 메시지가 저장됐다는 실시간 알림 (12 메시지, 정해야할것 12-B). 웹소켓 서버(Reverb)로 참여한 계정의 채널에 보낸다
 *   채널: users.{회원 계정 id}, trainers.{트레이너 id}, owners.{대표 id} (Conversation::getAccountChannelNames, 듣는 권한은 routes/channels.php)
 *   앱은 로그인한 동안 내 계정 채널 하나만 듣고, 받은 대화 id 로 그 대화의 최신 메시지 페이지와 대화 목록, 읽지 않은 수를 다시 받는다
 * 메시지 내용은 싣지 않는다. 받는 쪽마다 내가 보낸 메시지인지(is_mine)가 달라서 화면이 메시지 API 로 다시 받는다
 * 보내는 곳은 Conversation::sendMessage 다
 *   ShouldBroadcastNow: 큐에 넣지 않고 메시지를 저장한 요청 안에서 바로 보낸다. 큐 작업자가 앞의 알림, 푸시 작업을 처리하는 동안 대화 화면이 늦게 바뀌지 않게 한다
 *   ShouldDispatchAfterCommit: 메시지 저장 트랜잭션이 커밋된 뒤에 보낸다. 롤백되면 보내지 않는다
 *   ShouldRescue: 웹소켓 서버가 멈춰 보내지 못해도 오류는 로그에 남기고 메시지 저장 응답은 실패로 돌려주지 않는다.
 *     메시지는 이미 저장됐고, 실패로 돌려주면 화면이 다시 보내 같은 메시지가 두 번 저장된다. 웹소켓이 끊긴 화면은 다시 받기로 새 메시지를 받는다
 */
class MessageSent implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use Dispatchable;

    public function __construct(public Message $message)
    {
    }

    public function broadcastOn(): array
    {
        return collect($this->message->conversation->getAccountChannelNames())
            ->map(fn (string $channelName) => new PrivateChannel($channelName))
            ->all();
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->message->conversation_id,
            'message_id' => $this->message->id,
        ];
    }
}
