<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Traits\MasksMemberInfo;
use App\Traits\RespondsCurrentCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// 회원 계정. 트레이너 계정은 TrainerResource, 대표 계정은 OwnerResource, 관리자 계정은 AdminResource 다
/** @mixin User */
class UserResource extends JsonResource
{
    use MasksMemberInfo, RespondsCurrentCenter;

    public function toArray(Request $request): array
    {
        // 회원, 트레이너, 대표, 관리자는 id 가 겹칠 수 있어 계정 종류까지 같은지 본다
        $isSelf = $this->resource->is(auth()->user());
        // 연락처는 본인, 대표 경로, 관리자 경로 응답에만 넣는다 (00 공통 규칙 연락처, 이메일)
        $canSeeContact = $isSelf || $request->is('api/owner/*') || $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'name' => self::toMemberName($this->name, $request),
            'nickname' => $this->nickname,
            'contact' => $this->when($canSeeContact, fn () => self::toMemberContact($this->contact, $request)),
            ...$this->getCurrentCenterFields(),
            // 마케팅 수신 동의(알림설정 프로모션)는 본인, 관리자 경로 응답에만 넣는다. 대표, 트레이너가 볼 화면이 없다
            'marketing_agreed_at' => $this->when($isSelf || $request->is('api/admin/*'), $this->marketing_agreed_at),
            // 위치기반서비스 이용약관 동의. 비어 있으면 앱이 위치를 쓰기 전에 동의부터 받는다. 본인 응답에만 넣는다
            'location_agreed_at' => $this->when($isSelf, $this->location_agreed_at),
            'img' => $this->img()->useMedia(),
            'created_at' => $this->created_at,
            // 탈퇴 시각. withTrashed 로 딸려 가는 작성자, 상대에서 탈퇴를 구분한다
            'deleted_at' => $this->deleted_at,
            // 이용 정지 시각. 관리자만 본다
            'suspended_at' => $this->when($request->is('api/admin/*'), $this->suspended_at),
            'withdraw_reason' => $this->when($request->is('api/admin/*'), $this->withdraw_reason),
            'consent_records' => ConsentRecordResource::collection($this->whenLoaded('consentRecords')),
        ];
    }
}
