<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterUser;
use App\Models\Conversation;

/*
 * 트레이너앱 메시지 회원 대화 목록과 대화 상세 (12). 회원과의 대화와 대표가 보낸 대화가 같이 나온다 (정해야할것 12-A).
 * 회원은 이름만 내려간다 (CenterUserResource 트레이너 경로)
 */
class ConversationController extends ApiController
{
    /** 지금 센터에서 내가 참여한 대화 가운데 메시지가 있는 것, 최근 메시지순
     */
    public function index(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $conversations = Conversation::query()
            ->with(['centerUser', 'owner', 'latestMessage'])
            ->whereListedForTrainer(auth()->user(), $center->id)
            ->withUnreadCount(auth()->user())
            ->havingMessagesLatestFirst()
            ->paginate($request->per_page ?? 10);

        return ConversationResource::collection($conversations);
    }

    /** 회원 상세, 요청 상세 시트의 메시지. 지금 센터 명부의 앱과 이어진 회원과 대화를 열고, 이미 있으면 그 대화를 돌려준다
     */
    public function store(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUser = CenterUser::query()->where('center_id', $center->id)->find($request->center_user_id);

        if (!$centerUser) {
            return $this->failed(Conversation::NOT_CENTER_USER_MESSAGE);
        }

        if ($centerUser->user_id === null) {
            return $this->failed(Conversation::UNLINKED_USER_MESSAGE);
        }

        if (!Conversation::canEnter(auth()->id(), $centerUser->id)) {
            return $this->failed(Conversation::UNASSIGNED_USER_MESSAGE);
        }

        $conversation = Conversation::open($center, ConversationType::USER_TRAINER, $centerUser, auth()->user());

        return $this->success(ConversationResource::make($conversation->load('centerUser')));
    }

    // 대화 머리줄의 회원 이름 ("이지훈"), 대표와의 대화는 대표 이름. 회원과의 대화는 내가 그 회원을 차단한 행 id(block_id)로 차단과 해제를 고른다
    public function show(Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        $conversation = Conversation::query()
            ->with(['centerUser', 'owner'])
            ->withTrainerBlockId(auth()->id())
            ->findOrFail($conversation->id);
        $conversation->setAttribute('is_unassigned', (int) $conversation->isUnassigned());

        return $this->success(ConversationResource::make($conversation));
    }

    // 회원앱과 같다. 대표가 보낸 메시지도 읽음이 된다
    public function read(Conversation $conversation)
    {
        $failedMessage = $conversation->readBy(auth()->user());

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }

    // 대화 머리줄의 신고. 회원앱과 같다 (Conversation::reportBy)
    public function report(ConversationRequest $request, Conversation $conversation)
    {
        $range = $request->filled('first_message_id') ? [(int) $request->first_message_id, (int) $request->last_message_id] : [];
        $failedMessage = $conversation->reportBy(auth()->user(), $request->reason, $request->detail, $range);

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }
}
