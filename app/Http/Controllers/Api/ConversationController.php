<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConversationType;
use App\Http\Requests\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Trainer;

/*
 * 회원앱 메시지 대화 목록과 대화 (12). 트레이너와의 대화와 대표가 보낸 대화가 같이 나온다 (정해야할것 12-A).
 * 목록은 지금 센터 명부 행의 대화만 본다
 */
class ConversationController extends ApiController
{
    /** 지금 센터 명부 행의 대화 가운데 메시지가 있는 것, 최근 메시지순. 더보기가 없어 프론트는 무한스크롤로 받는다
     */
    public function index(ConversationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $conversations = Conversation::query()
            ->with(['centerUser', 'trainer', 'owner', 'latestMessage'])
            ->whereListedForUser($centerUser)
            ->withUnreadCount(auth()->user())
            ->withBlockId(auth()->id())
            ->havingMessagesLatestFirst()
            ->paginate($request->per_page ?? 10);

        return ConversationResource::collection($conversations);
    }

    /** 홈 메시지 아이콘의 점: 대화 목록과 같은 대화 가운데 상대가 보낸 읽지 않은 메시지가 있는 대화 수 (메시지 수가 아니다. 트레이너 홈 문의 카드와 같은 기준, 정해야할것 연동-27).
     * 지금 센터 명부 행이 없으면 실패가 아니라 0 이다. 홈에 들어올 때마다 부르는 점이라 실패하면 홈마다 같은 알림이 한 번 더 뜨고(공지 2행도 같은 문구로 막는다),
     * 대화 목록이 보여 줄 대화도 없다 (트레이너 홈 문의 카드와 같다)
     */
    public function unreadCount()
    {
        $centerUser = $this->findCurrentCenterUser();

        if ($centerUser === null) {
            return $this->success(['unread_conversation_count' => 0]);
        }

        return $this->success([
            'unread_conversation_count' => Conversation::query()
                ->whereListedForUser($centerUser)
                ->whereHasUnreadFor(auth()->user())
                ->count(),
        ]);
    }

    /** 트레이너 프로필의 메시지. 지금 센터에 활동중인 트레이너와 대화를 열고, 이미 있으면 그 대화를 돌려준다
     */
    public function store(ConversationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $trainer = Trainer::query()->find($request->trainer_id);

        // trainers 에 없는 id, 다른 센터 트레이너, 휴직, 퇴사를 같은 문구로 막는다
        if (!$trainer || !CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            return $this->failed(Conversation::NOT_CENTER_TRAINER_MESSAGE);
        }

        if (!Conversation::canEnter($trainer->id, $centerUser->id)) {
            return $this->failed(Conversation::UNASSIGNED_TRAINER_MESSAGE);
        }

        $conversation = Conversation::open($centerUser->center, ConversationType::USER_TRAINER, $centerUser, $trainer);

        return $this->success(ConversationResource::make($this->findWithHeader($conversation->id)));
    }

    // 대화 머리줄의 상대 이름과 차단 상태
    public function show(Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return $this->success(ConversationResource::make($this->findWithHeader($conversation->id)));
    }

    // 대화를 열 때, 새 메시지를 받을 때 상대가 보낸 메시지를 읽음으로 바꾼다
    public function read(Conversation $conversation)
    {
        $failedMessage = $conversation->readBy(auth()->user());

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }

    /** 대화 머리줄의 신고 (사용자 지시 12-14 Apple 1.2 심사 대응). 트레이너와의 대화와 대표가 보낸 대화를 신고하고, 관리자 대화 목록이 신고로 거른다
     */
    public function report(ConversationRequest $request, Conversation $conversation)
    {
        $failedMessage = $conversation->reportBy(auth()->user(), $request->reason);

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }

    private function findWithHeader(int $conversationId): Conversation
    {
        $conversation = Conversation::query()
            ->with(['centerUser', 'trainer', 'owner'])
            ->withBlockId(auth()->id())
            ->findOrFail($conversationId);

        return $conversation->setAttribute('is_trainer_resigned', (int) $conversation->isTrainerResigned())
            ->setAttribute('is_unassigned', (int) $conversation->isUnassigned());
    }
}
