<?php

namespace App\Exceptions;

// 토스페이먼츠에 연결하지 못했다 (타임아웃 등). 토스가 요청을 받아 처리했는지 알 수 없어서,
// 결제 승인이면 결제를 조회하거나 취소해 실제 상태를 맞춘다 (Api\PtBookingController::confirmOrder, payments:close-unconfirmed-orders)
class TossConnectionException extends TossPaymentException
{
}
