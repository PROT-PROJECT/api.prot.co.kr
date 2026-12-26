<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;

// 트레이너 이번달 PT 현황의 결제 내역 행과 마이의 결제 내역. 상세는 목록 값으로 화면이 그린다
class PaymentController extends ApiController
{
    /** 지금 센터에서 내가 담당인 이번달 결제. 환불한 결제도 status 로 구분해 내려준다.
     * 한 달 범위이고 화면에 페이지, 더보기가 없어 모두 내려준다. 회원은 이름만 내려간다 (CenterUserResource 트레이너 경로)
     */
    public function index()
    {
        $center = auth()->user()->getCurrentCenter();

        // 같은 화면의 요약 카드(SettlementController)가 0 을 돌려주는 것과 맞춰 빈 목록이다
        if ($center === null) {
            return PaymentResource::collection(collect());
        }

        $payments = Payment::query()
            ->with(['centerUser', 'ptBooking', 'ptTicket'])
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString())
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        return PaymentResource::collection($payments);
    }
}
