<?php

namespace App\Http\Resources;

use App\Models\CenterUser;
use App\Models\User;
use App\Traits\MasksMemberInfo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CenterUser */
class CenterUserResource extends JsonResource
{
    use MasksMemberInfo;

    public function toArray(Request $request): array
    {
        // 트레이너에게는 회원 이름만 내려준다 (00 공통 규칙 연락처, 이메일)
        if ($request->is('api/trainer/*')) {
            return [
                'id' => $this->id,
                'name' => $this->name,
                // 트레이너 기준 UserStatus (07 요청 상세 "이용중"). 로그인한 트레이너의 연결(trainerUsers)을 실은 응답에만 넣는다
                'status' => $this->when($this->relationLoaded('trainerUsers'), fn () => $this->getTrainerUserStatus(auth()->id())),
            ];
        }

        // 연락처, 이메일은 본인(이어진 회원 계정), 대표 경로, 관리자 경로 응답에만 넣는다. 관리자, 트레이너는 id 가 같아도 본인이 아니다
        $isLinkedUser = auth()->user() instanceof User && auth()->id() === $this->user_id;
        $canSeeContact = $isLinkedUser || $request->is('api/owner/*') || $request->is('api/admin/*');
        $canSeeEmail = $isLinkedUser || $request->is('api/owner/*');

        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'user_id' => $this->user_id,
            'name' => self::toMemberName($this->name, $request),
            'contact' => $this->when($canSeeContact, fn () => self::toMemberContact($this->contact, $request)),
            'email' => $this->when($canSeeEmail, $this->email),
            'joined_on' => $this->joined_on,
            'created_at' => $this->created_at,
            // 대표 기준 UserStatus. 이름만 필요한 목록에서 회원마다 계산하지 않게 withUserStatusValues 로 읽은 응답에만 넣는다
            'status' => $this->whenHas('has_alive_membership', fn () => $this->getUserStatus()),
            // 대표 회원 표 방문 수 "30회", 그 아래 "오늘 18:30" (04 CheckIn). withBoardValues 로 읽은 응답에만 넣는다
            'check_in_count' => $this->whenCounted('checkIns'),
            'last_checked_in_at' => $this->whenHas('last_checked_in_at'),
            'membership' => MembershipResource::make($this->whenLoaded('currentMembership')),
            'pt_ticket' => PtTicketResource::make($this->whenLoaded('currentPtTicket')),
            'user' => UserResource::make($this->whenLoaded('user')),
            // 관리자 명부 목록, 상세의 센터 이름
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
