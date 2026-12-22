<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Trainer;

/*
 * 대표 웹 회원 메시지 패널, 트레이너와 대화 패널 (12). 패널을 열 때 한 번 불러 대화를 열고(있으면 그 대화) 받은 id 로 메시지를 받는다.
 * 대표는 지금 센터의 대화만 다룬다. 읽지 않은 수를 보여 주는 화면이 없어 목록과 읽음 API 가 없다
 */
class ConversationController extends ApiController
{
    public function store(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($request->filled('center_user_id')) {
            $centerUser = CenterUser::query()->where('center_id', $center->id)->find($request->center_user_id);

            if (!$centerUser) {
                return $this->failed(Conversation::NOT_CENTER_USER_MESSAGE);
            }

            // 대표 웹 연동필요 회원 (정해야할것 12-E)
            if ($centerUser->user_id === null) {
                return $this->failed(Conversation::UNLINKED_USER_MESSAGE);
            }

            $conversation = Conversation::open($center, ConversationType::OWNER_USER, $centerUser, null);

            // 회원 메시지 패널 부제 "담당 트레이너 · 김민수" 는 지금 PT 이용권의 트레이너다
            // 앱을 탈퇴한 회원(user.deleted_at)이면 패널이 지난 대화만 보여주고 입력칸을 막는다. 보내기는 canSend 가 막는다 (사용자 지시 12-11)
            return $this->success(ConversationResource::make($conversation->load([
                'centerUser.currentPtTicket' => fn ($ptTicketQuery) => $ptTicketQuery->withUsedCount(),
                'centerUser.currentPtTicket.trainer',
                'centerUser.user',
            ])));
        }

        // 휴직, 퇴사 트레이너도 트레이너 표에 있어 소속 행이 있으면 연다
        // 앱을 탈퇴한 트레이너도 소속 행이 남아 트레이너 표에 있어 연다. 패널이 지난 대화만 보여주고(trainer.deleted_at) 보내기는 canSend 가 막는다 (사용자 지시 12-11)
        $trainer = Trainer::withTrashed()->find($request->trainer_id);
        $isCenterTrainer = $trainer && CenterTrainer::query()
            ->where('center_id', $center->id)
            ->where('trainer_id', $trainer->id)
            ->exists();

        if (!$isCenterTrainer) {
            return $this->failed(Conversation::NOT_CENTER_TRAINER_MESSAGE);
        }

        $conversation = Conversation::open($center, ConversationType::OWNER_TRAINER, null, $trainer);

        return $this->success(ConversationResource::make($conversation->load('trainer')));
    }
}
