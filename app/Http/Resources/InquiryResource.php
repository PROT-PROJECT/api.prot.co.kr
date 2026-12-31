<?php

namespace App\Http\Resources;

use App\Models\Inquiry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 문의. 회원 문의내역의 날짜와 답변 날짜, 대표 패널의 "30분 전" 과 상세의 "5월 19일 20:41 접수" 는 created_at, answered_at 으로 프론트가 만든다.
 * 회원 문의내역의 답변 카드와 확인중 줄, 대표 패널의 미응답 점은 status 로 나눈다
 */
/** @mixin Inquiry */
class InquiryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 대표 경로는 익명 문의의 회원을 내려주지 않는다. 명부 행 id 가 남으면 대표 웹 회원 관리에서 누구인지 찾을 수 있다 (정해야할것 14-B). 회원 본인과 관리자는 본다
        $isUserHidden = $request->is('api/owner/*') && $this->is_anonymous;

        // 관리자에게는 원문 열람(배정된 담당자, 사유 기록) 응답에만 제목, 내용, 답변을 싣는다. 첨부 사진은 별도 승인이 필요해 장수만 싣는다.
        // 가린 제목은 null 이 아니라 빈 글자다 (배포돼 있는 관리자 화면이 글자 함수를 쓴다)
        $isAdmin = $request->is('api/admin/*');
        $isContentHidden = $isAdmin && !$request->is('api/admin/*/*/original');
        $photos = $this->photoImgs()->useMedia();

        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'center_user_id' => $isUserHidden ? null : $this->center_user_id,
            'type' => $this->type,
            'title' => $isContentHidden ? '' : $this->title,
            'description' => $isContentHidden ? null : $this->description,
            'is_anonymous' => $this->is_anonymous,
            'answer' => $isContentHidden ? null : $this->answer,
            'answered_at' => $this->answered_at,
            'status' => $this->getStatus(),
            'photo_imgs' => $isAdmin ? [] : $photos,
            'photo_count' => $this->when($isAdmin, fn () => count($photos)),
            'created_at' => $this->created_at,
            // 문의를 받는 센터. 회원 접수 응답이 싣는다 (문의 완료 모달의 센터 이름, 주소)
            'center' => CenterResource::make($this->whenLoaded('center')),
            // 문의한 회원. 명부에서 지운 회원도 이름이 보인다. 대표 경로는 이어진 회원 계정(user, deleted_at 으로 탈퇴 구분)을 같이 싣는다
            'center_user' => $isUserHidden ? null : CenterUserResource::make($this->whenLoaded('centerUser')),
            'assigned_admin' => AdminResource::make($this->whenLoaded('assignedAdmin')),
            'can_view_original' => $this->when($request->is('api/admin/*'), fn () => (int) $this->resource->canViewOriginalBy(auth()->user())),
        ];
    }
}
