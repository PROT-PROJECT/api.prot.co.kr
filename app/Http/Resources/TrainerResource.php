<?php

namespace App\Http\Resources;

use App\Models\Trainer;
use App\Traits\RespondsCurrentCenter;
use App\Utils\StringUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 트레이너 계정 (가입, 로그인 응답, 내 정보, 다른 행에 딸려 가는 트레이너). 프로필과 리뷰 값을 붙인 것은 TrainerDetailResource 다.
 * 연락처는 본인, 대표 경로, 관리자 경로 응답에만 넣는다. 회원 경로에서 트레이너는 연락처 없이 내려간다 (00 공통 규칙 연락처, 이메일)
 */
/** @mixin Trainer */
class TrainerResource extends JsonResource
{
    use RespondsCurrentCenter;

    public function toArray(Request $request): array
    {
        // 회원과 트레이너는 id 가 겹칠 수 있어 계정 종류까지 같은지 본다
        $isSelf = $this->resource->is(auth()->user());
        $canSeeContact = $isSelf || $request->is('api/owner/*') || $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'name' => $this->name,
            // 관리자 대화 화면의 연락처는 가린다 (가리지 않은 값은 승인을 받아 원문에서 연다)
            'contact' => $this->when($canSeeContact, $request->is('api/admin/conversations*') && $this->contact !== null ? StringUtils::maskContact($this->contact) : $this->contact),
            'gender' => $this->gender,
            ...$this->getCurrentCenterFields(),
            // 마케팅 수신 동의(알림설정 프로모션)는 본인, 관리자 경로 응답에만 넣는다
            'marketing_agreed_at' => $this->when($isSelf || $request->is('api/admin/*'), $this->marketing_agreed_at),
            // 위치기반서비스 이용약관 동의. 비어 있으면 앱이 위치를 쓰기 전에 동의부터 받는다. 본인 응답에만 넣는다
            'location_agreed_at' => $this->when($isSelf, $this->location_agreed_at),
            'img' => $this->img()->useMedia(),
            'created_at' => $this->created_at,
            // 탈퇴 시각. withTrashed 로 딸려 가는 트레이너에서 탈퇴를 구분한다
            'deleted_at' => $this->deleted_at,
            // 이용 정지 시각. 관리자만 본다
            'suspended_at' => $this->when($request->is('api/admin/*'), $this->suspended_at),
            // 회원에게 트레이너 코드를 알려 주는 것은 트레이너 본인이다. 관리자는 모두 본다
            'trainer_code' => $this->when($isSelf || $request->is('api/admin/*'), $this->trainer_code),
            'consent_records' => ConsentRecordResource::collection($this->whenLoaded('consentRecords')),
        ];
    }
}
