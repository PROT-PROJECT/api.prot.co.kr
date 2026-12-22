<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

// 토스페이먼츠 결제 승인, 조회, 취소가 실패했다. 메시지는 토스가 돌려준 문구다 (App\Services\TossPayments, TossBilling)
// 환불의 결제 취소는 환불로 남긴 트랜잭션 안에서 불러 이 예외로 롤백되게 하고, 컨트롤러가 받아 403 으로 돌려준다
class TossPaymentException extends RuntimeException
{
    // tossCode: 토스 오류 코드(REJECT_CARD_PAYMENT 등). httpStatus: 토스 응답의 HTTP 상태. 토스의 답을 받지 못했으면(TossConnectionException) 둘 다 null 이다
    // 이용요금 자동결제가 카드 거절과 우리 쪽 설정 오류를 나눌 때 쓴다 (TossBilling::isConfigurationError)
    public function __construct(
        string $message,
        public readonly ?string $tossCode = null,
        public readonly ?int $httpStatus = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
