<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/*
 * 토스페이먼츠 결제 승인, 조회, 취소 (회원앱 PT 예약 신청 때 결제, 정해야할것 00-5).
 * 시크릿 키는 결제 주문을 결제한 키다 (PtBookingOrder::getTossSecretKey). 운영서버는 결제 대금이 센터 계좌로 정산되도록 센터마다 토스페이먼츠에 가입해 받은 키(CenterTossKey)를,
 * 로컬과 개발서버는 .env 의 토스 테스트 키(TOSS_SECRET_KEY)를 쓴다.
 * 토스가 실패로 답하면 토스 문구로 TossPaymentException 을, 연결하지 못하면(타임아웃 등) TossConnectionException 을 던진다.
 * 결제 승인은 트랜잭션 밖에서 부르고(토스를 기다리는 동안 잠금을 쥐지 않게), 환불의 결제 취소는 환불로 남긴 트랜잭션의 마지막에 불러 실패하면 환불이 롤백되게 한다
 */
class TossPayments
{
    public static function baseUrl(): string
    {
        return config('services.toss.base_url');
    }

    const TIMEOUT_SECONDS = 30;

    const CONNECTION_FAILED_MESSAGE = '결제사에 연결하지 못했습니다. 잠시 뒤 다시 시도해주세요.';

    const FAILED_MESSAGE = '결제를 처리하지 못했습니다.';

    const FIND_FAILED_MESSAGE = '토스페이먼츠에서 결제 정보를 조회하지 못했습니다. 잠시 뒤 다시 시도해주세요.';

    // 결제 status 가운데 결제가 끝난 값. 가상계좌 입금 대기(WAITING_FOR_DEPOSIT) 같은 값은 끝나지 않은 결제다
    const DONE_STATUS = 'DONE';

    // 돈이 오가지 않고 끝난 결제 status (취소, 결제창에서 그만둠, 만료)
    const ENDED_STATUSES = ['CANCELED', 'PARTIAL_CANCELED', 'ABORTED', 'EXPIRED'];

    // 아직 승인을 기다리는 결제 status. 승인하지 않으면 토스가 시간이 지나 만료한다
    const WAITING_STATUSES = ['READY', 'IN_PROGRESS'];

    // 받는 결제 수단 (결제 method 의 토스 문구). 결제위젯 기본 UI 의 카드, 계좌이체(퀵계좌이체 포함), 간편결제다.
    // 그 밖의 수단(가상계좌, 휴대폰, 상품권 등)은 받지 않는다 (사용자 지시 11-30)
    const PAYMENT_METHODS = [
        '카드' => PaymentMethod::CARD,
        '계좌이체' => PaymentMethod::TRANSFER,
        '간편결제' => PaymentMethod::EASY_PAY,
    ];

    // 계좌이체한 은행, 증권사 코드(transfer.bankCode)의 이름. 토스 문서의 은행 코드, 증권사 코드 표 그대로다 (https://docs.tosspayments.com/codes/org-codes)
    const BANK_NAMES = [
        '39' => '경남은행', '34' => '광주은행', '12' => '단위농협(지역농축협)', '32' => '부산은행', '45' => '새마을금고',
        '64' => '산림조합', '88' => '신한은행', '48' => '신협', '27' => '씨티은행', '20' => '우리은행',
        '71' => '우체국예금보험', '50' => '저축은행중앙회', '37' => '전북은행', '35' => '제주은행', '90' => '카카오뱅크',
        '89' => '케이뱅크', '92' => '토스뱅크', '81' => '하나은행', '54' => '홍콩상하이은행', '60' => 'Bank of America',
        '03' => 'IBK기업은행', '06' => 'KB국민은행', '31' => 'iM뱅크(대구)', '02' => '한국산업은행', '11' => 'NH농협은행',
        '23' => 'SC제일은행', '07' => 'Sh수협은행', '30' => '수협중앙회',
        'S8' => '교보증권', 'SE' => '대신증권', 'SK' => '메리츠증권', 'S5' => '미래에셋증권', 'SM' => '부국증권',
        'S3' => '삼성증권', 'SN' => '신영증권', 'S2' => '신한금융투자', 'S0' => '유안타증권', 'SJ' => '유진투자증권',
        'SQ' => '카카오페이증권', 'SB' => '키움증권', 'ST' => '토스증권', 'SR' => '펀드온라인코리아(한국포스증권)', 'SH' => '하나금융투자',
        'S9' => '아이엠증권', 'S6' => '한국투자증권', 'SG' => '한화투자증권', 'SA' => '현대차증권', 'SI' => 'DB금융투자',
        'S4' => 'KB증권', 'SP' => 'KTB투자증권(다올투자증권)', 'SO' => 'LIG투자증권', 'SL' => 'NH투자증권', 'SD' => 'SK증권',
    ];

    // 결제 승인. 결제창에서 돌아온 결제 키와 서버 주문의 주문번호, 금액으로 승인한다. 토스 Payment 객체를 돌려준다
    // 같은 주문번호로 다시 부르면 멱등 키로 첫 승인 결과를 받는다
    public static function confirm(string $secretKey, string $paymentKey, string $orderId, int $amount): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => "confirm-{$orderId}"])
            ->post(self::baseUrl() . '/payments/confirm', [
                'paymentKey' => $paymentKey,
                'orderId' => $orderId,
                'amount' => $amount,
            ]));
    }

    // 결제 조회. 승인 요청이 연결 오류로 끝나 토스에서 승인됐는지 모를 때 실제 상태를 본다. 토스 Payment 객체를 돌려준다
    public static function find(string $secretKey, string $paymentKey): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request->get(self::baseUrl() . "/payments/{$paymentKey}"), self::FIND_FAILED_MESSAGE);
    }

    // 결제 취소 (환불). 금액이 없으면 남은 금액 전부를 취소한다. 한 결제는 한 번만 환불하므로 결제 키로 멱등 키를 만든다
    public static function cancel(string $secretKey, string $paymentKey, string $cancelReason, ?int $cancelAmount = null): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => "cancel-{$paymentKey}"])
            ->post(self::baseUrl() . "/payments/{$paymentKey}/cancel", [
                'cancelReason' => $cancelReason,
                ...($cancelAmount === null ? [] : ['cancelAmount' => $cancelAmount]),
            ]));
    }

    // 결제의 수단을 PaymentMethod 로 바꾼다. 받지 않는 수단이거나 토스 응답의 수단이 비어 있으면(null) null
    public static function getPaymentMethod(array $tossPayment): ?string
    {
        return self::PAYMENT_METHODS[$tossPayment['method'] ?? ''] ?? null;
    }

    // 계좌이체한 은행 이름. 계좌이체가 아니면 null 이다. 토스가 새로 더해 표에 없는 코드는 코드를 그대로 돌려준다
    public static function getBankName(array $tossPayment): ?string
    {
        $bankCode = data_get($tossPayment, 'transfer.bankCode');

        return $bankCode === null ? null : self::BANK_NAMES[$bankCode] ?? $bankCode;
    }

    // failedMessage: 토스가 문구 없이 실패로 답할 때 쓸 문구
    // 토스 API 인증은 시크릿 키를 사용자 이름으로, 비밀번호는 비워둔 Basic 인증이다. 센터 이용요금 자동결제(TossBilling)도 이 함수로 부른다
    // 빌링키 삭제처럼 본문 없이 성공으로 답하는 API 는 빈 배열을 돌려준다
    public static function handle(string $secretKey, \Closure $send, string $failedMessage = self::FAILED_MESSAGE, int $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        try {
            /** @var Response $response */
            $response = $send(Http::withBasicAuth($secretKey, '')->acceptJson()->timeout($timeoutSeconds));
        } catch (ConnectionException) {
            throw new TossConnectionException(self::CONNECTION_FAILED_MESSAGE);
        }

        if ($response->failed()) {
            throw new TossPaymentException($response->json('message') ?? $failedMessage, $response->json('code'), $response->status());
        }

        return $response->json() ?? [];
    }
}
