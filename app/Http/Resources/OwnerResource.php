<?php

namespace App\Http\Resources;

use App\Models\Owner;
use App\Traits\RespondsCurrentCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 대표 계정 (가입, 로그인 응답, 내 정보, 다른 행에 딸려 가는 대표: 대화 상대, 메시지 보낸 사람, 센터 대표).
 * 연락처, 이메일은 본인, 대표 경로, 관리자 경로 응답에만 넣는다 (00 공통 규칙 연락처, 이메일)
 */
/** @mixin Owner */
class OwnerResource extends JsonResource
{
    use RespondsCurrentCenter;

    public function toArray(Request $request): array
    {
        // 회원, 트레이너, 관리자와 대표는 id 가 겹칠 수 있어 계정 종류까지 같은지 본다
        $isSelf = $this->resource->is(auth()->user());
        $canSeeContact = $isSelf || $request->is('api/owner/*') || $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => $this->when($canSeeContact, $this->contact),
            'email' => $this->when($canSeeContact, $this->email),
            ...$this->getCurrentCenterFields(),
            'created_at' => $this->created_at,
            // 탈퇴 시각. withTrashed 로 딸려 가는 대표에서 탈퇴를 구분한다
            'deleted_at' => $this->deleted_at,
        ];
    }
}
