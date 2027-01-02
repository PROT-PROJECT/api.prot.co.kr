<?php

namespace App\Http\Resources;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterHour;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Center */
class CenterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = auth()->user();

        $isOperationAdmin = $request->is('api/admin/*') && $user instanceof Admin && $user->hasRole(AdminRole::SUPER, AdminRole::GENERAL);
        $isOwnerOrAdmin = $request->is('api/owner/*') || $isOperationAdmin;

        // 비콘 UUID 와 번호는 회원앱이 지금 센터 비콘을 감지할 때 쓴다. 대표(설정 체크인 비콘 카드)와 관리자가 넣고 본다 (사용자 지시 12-11)
        // 로그인 없이 열린 센터 목록에는 넣지 않고 회원에게는 본인의 지금 센터만 준다 (00 Center RESOURCE)
        // 지금 센터는 계정 응답과 같은 센터다 (화면이 보낸 센터를 쓸 수 있으면 그 센터, 아니면 저장된 지금 센터. HasCurrentCenter::getRespondedCenterId)
        $isUserCurrentCenter = $user instanceof User && $user->getRespondedCenterId() === $this->id;
        $isBeaconShown = $isOwnerOrAdmin || $isUserCurrentCenter;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => $this->contact,
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'introduction' => $this->introduction,
            ...$this->getCancelRule(),
            'booking_cancel_scheduled' => $this->getPendingCancelRule(),
            'lesson_confirm_hours' => (int) ($this->lesson_confirm_hours ?? 24),
            'is_point_enabled' => (int) $this->is_point_enabled,
            'can_enable_point' => $this->when($request->is('api/owner/*'), fn () => $this->canEnablePoint() ? 1 : 0),
            'logo_img' => $this->logoImg()->useMedia(),
            'photo_imgs' => $this->photoImgs()->useMedia(),
            // 가입 코드는 "트레이너에게만 공유하세요" 라 대표, 관리자 응답에만 넣는다
            'code' => $this->when($isOwnerOrAdmin, $this->code),
            'trainer_invite_code' => $this->when($isOwnerOrAdmin, $this->trainer_invite_code),
            'trainer_invite_expires_at' => $this->when($isOwnerOrAdmin, fn () => $this->trainer_invite_expires_at?->format('Y-m-d H:i:s')),
            'business_number' => $this->when($isOwnerOrAdmin, $this->business_number),
            // 비콘 UUID 가 null 이면 비콘이 없는 센터라 회원앱이 비콘을 감지하지 않고 체크인 QR 로 체크인한다
            // 대표 웹은 비콘이 없는 센터에만 체크인 QR 카드를 그린다 (사용자 지시 12-11)
            'beacon_uuid' => $this->when($isBeaconShown, $this->beacon_uuid),
            'beacon_major' => $this->when($isBeaconShown, $this->beacon_major),
            'check_in_code' => $this->when($isOwnerOrAdmin, $this->check_in_code),
            // 코드 발급 완료 화면의 발급일
            'created_at' => $this->when($isOwnerOrAdmin, $this->created_at),
            // 대표 웹 설정의 토스페이먼츠 결제 카드가 보여줄 등록한 클라이언트 키. 키를 싣는 대표 API 만 넣고, 등록하지 않았으면 null 이다. 시크릿 키는 내려주지 않는다
            'toss_client_key' => $this->whenLoaded('tossKey', fn () => $this->tossKey->client_key),
            // 프로티에 내는 이용요금을 결제해 지금 쓸 수 있는 센터인지 (1, 0). 대표 웹, 트레이너 소속 센터 목록, 관리자처럼 구독을 실은 API 만 넣는다 (고객 답 12-14)
            'is_usable' => $this->whenLoaded('subscription', fn () => $this->isUsable() ? 1 : 0),
            // 구독 정보(금액, 이용 기간, 카드)는 대표와 관리자에게만 준다
            'subscription' => $this->when($isOwnerOrAdmin && $this->resource->relationLoaded('subscription'), fn () => CenterSubscriptionResource::make($this->subscription)),
            // 요청 위치에서 거리(km). 위치를 받는 목록, 자세히보기가 채우고 그 밖에는 null 이다
            'distance' => $this->distance,
            'today_hour' => CenterHourResource::make($this->whenLoaded('todayOperationHour')),
            'hours' => CenterHourResource::collection($this->whenLoaded('operationHours', fn () => CenterHour::sortByWeekday($this->operationHours))),
            'consultation_hours' => CenterHourResource::collection($this->whenLoaded('consultationHours', fn () => CenterHour::sortByWeekday($this->consultationHours))),
            'facilities' => CenterFacilityResource::collection($this->whenLoaded('facilities')),
            'membership_products' => MembershipProductResource::collection($this->whenLoaded('membershipProducts')),
            'owner' => OwnerResource::make($this->whenLoaded('owner')),
            'users_count' => $this->whenCounted('centerUsers'),
            'trainers_count' => $this->whenCounted('centerTrainers'),
        ];
    }
}
