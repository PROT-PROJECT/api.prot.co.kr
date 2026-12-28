<?php

namespace App\Services;

use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use Illuminate\Http\Client\PendingRequest;

/*
 * 토스페이먼츠 자동결제(빌링). 센터가 프로티에 내는 월 이용요금을 매달 결제한다 (고객 답 12-14, SubscriptionBilling).
 * 키는 프로티 명의 토스페이먼츠 계정의 API 개별 연동 시크릿 키(.env TOSS_BILLING_SECRET_KEY)다. 회원이 센터에 내는 PT 결제의 키(TOSS_SECRET_KEY, CenterTossKey)와 섞지 않는다.
 * 토스페이먼츠는 정해진 날 자동으로 결제해주지 않고 자동결제가 끝났다는 웹훅도 없어서, 우리 서버가 결제일마다 부르고 답을 받지 못하면 주문번호로 조회한다.
 * 빌링키는 카드 정보를 대신하는 값이라 로그와 응답에 남기지 않는다
 */
class TossBilling
{
    // 자동결제 승인은 60초까지 걸린다 (토스 문서). 그보다 먼저 끊으면 결제된 것을 모르게 된다
    const CHARGE_TIMEOUT_SECONDS = 70;

    const ISSUE_FAILED_MESSAGE = '카드를 등록하지 못했습니다.';

    // 빌링키가 토스에 없거나 쓸 수 없다. 이미 삭제한 빌링키를 다시 삭제할 때도 이 코드로 답한다 (테스트 키로 확인 12-14)
    const INVALID_BILLING_KEY_CODE = 'INVALID_BILL_KEY_REQUEST';

    // 같은 주문번호의 요청을 처리하고 있거나 이미 처리한 오류 코드. 앞 요청이 결제됐을 수 있다
    const DUPLICATED_REQUEST_CODES = [
        'DUPLICATED_ORDER_ID', 'DUPLICATED_REQUEST', 'ALREADY_PROCESSING_REQUEST', 'ALREADY_PROCESSED_PAYMENT', 'ALREADY_COMPLETED_PAYMENT',
    ];

    /*
     * 카드사의 답이 아니라 우리 쪽 설정이나 요청이 잘못됐을 때의 오류 코드 (상점 키, 상점 정보, 자동결제 계약, 요청 값, 결제수단 점검).
     * 센터의 카드와 상관없어 결제 실패로 세지 않는다. 키를 잘못 넣었을 때 모든 센터가 이용 종료로 처리되지 않게 한다.
     * 카드 때문에 날 수 있는 코드(NOT_SUPPORTED_CARD_TYPE 등)는 넣지 않는다. 넣으면 대표에게 알리지도 이용을 끝내지도 않고 매일 다시 결제하기만 한다
     */
    const CONFIGURATION_ERROR_CODES = [
        'INVALID_API_KEY', 'UNAUTHORIZED_KEY', 'INCORRECT_BASIC_AUTH_FORMAT', 'API_KEY_ACCESS_DENIED', 'API_VERSION_UPDATE_NEEDED',
        'NOT_FOUND', 'NOT_FOUND_HTTP_METHOD', 'NOT_FOUND_MERCHANT', 'NOT_FOUND_MERCHANT_INTEGRATION', 'NOT_FOUND_TERMINAL_ID',
        'FORBIDDEN_REQUEST', 'FORBIDDEN_CONSECUTIVE_REQUEST', 'MAINTAINED_METHOD',
        'NOT_SUPPORTED_METHOD', 'NOT_SUPPORTED_PROCESS',
        'INVALID_REQUEST', 'INVALID_REQUIRED_PARAM', 'INVALID_IDEMPOTENCY_KEY', 'NOT_MATCHES_CUSTOMER_KEY', 'INVALID_CUSTOMER_KEY',
        'INVALID_ORDER_ID', 'INVALID_ORDER_NAME', 'REQUIRED_AMOUNT', 'BELOW_MINIMUM_AMOUNT', 'BELOW_ZERO_AMOUNT',
    ];

    // 카드 발급사 코드(card.issuerCode)의 이름. 토스 문서의 카드사 코드 표다 (https://docs.tosspayments.com/codes/org-codes)
    const CARD_COMPANY_NAMES = [
        '3K' => '기업BC카드', '46' => '광주은행', '71' => '롯데카드', '30' => '한국산업은행', '31' => 'BC카드',
        '51' => '삼성카드', '38' => '새마을금고', '41' => '신한카드', '62' => '신협', '36' => '씨티카드',
        '33' => '우리BC카드', 'W1' => '우리카드', '37' => '우체국예금보험', '39' => '저축은행중앙회', '35' => '전북은행',
        '42' => '제주은행', '15' => '카카오뱅크', '3A' => '케이뱅크', '24' => '토스뱅크', '21' => '하나카드',
        '61' => '현대카드', '11' => 'KB국민카드', '91' => 'NH농협카드', '34' => 'Sh수협은행',
        '6D' => '다이너스 클럽', '4M' => '마스터카드', '3C' => '유니온페이', '7A' => '아메리칸 익스프레스', '4J' => 'JCB', '4V' => 'VISA',
    ];

    // 이 서버가 이용요금을 자동결제로 받는지. 키가 없는 서버는 이용요금을 결제하지 않고 센터는 결제 없이 이용한다
    public static function isEnabled(): bool
    {
        return filled(config('services.toss_billing.secret_key'));
    }

    // 빌링키 발급. 카드 등록창이 돌려준 인증 키(authKey, 한 번만 쓸 수 있다)와 구매자 값으로 부른다. 토스 Billing 객체(billingKey, card)를 돌려준다. 빌링키는 다시 조회할 수 없다
    public static function issue(string $authKey, string $customerKey): array
    {
        return self::handle(fn (PendingRequest $request) => $request->post(TossPayments::baseUrl() . '/billing/authorizations/issue', [
            'authKey' => $authKey,
            'customerKey' => $customerKey,
        ]), self::ISSUE_FAILED_MESSAGE);
    }

    // 등록한 카드로 결제. 토스 Payment 객체를 돌려준다. 같은 주문번호로 다시 부르면 멱등키로 첫 결과를 받아 두 번 결제되지 않는다
    public static function charge(string $billingKey, string $customerKey, int $amount, string $orderId, string $orderName): array
    {
        return self::handle(fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => "billing-{$orderId}"])
            ->post(self::getBillingKeyUrl($billingKey), [
                'customerKey' => $customerKey,
                'amount' => $amount,
                'orderId' => $orderId,
                'orderName' => $orderName,
            ]), timeoutSeconds: self::CHARGE_TIMEOUT_SECONDS);
    }

    // 주문번호로 결제 조회. 결제 요청의 답을 받지 못했을 때 결제됐는지 본다. 토스에 그 주문의 결제가 없으면 null 이다
    public static function findByOrderId(string $orderId): ?array
    {
        try {
            return self::handle(fn (PendingRequest $request) => $request->get(TossPayments::baseUrl() . "/payments/orders/{$orderId}"), TossPayments::FIND_FAILED_MESSAGE);
        } catch (TossPaymentException $exception) {
            if ($exception->httpStatus === 404) {
                return null;
            }

            throw $exception;
        }
    }

    // 이용요금 환불 (관리자). 결제할 때와 같은 키로 취소한다
    public static function cancel(string $paymentKey, string $cancelReason, int $cancelAmount): array
    {
        return TossPayments::cancel(self::getSecretKey(), $paymentKey, $cancelReason, $cancelAmount);
    }

    // 빌링키 삭제. 이용이 끝났거나 카드를 바꿔 쓰지 않는 빌링키를 토스에서 지운다
    public static function delete(string $billingKey): void
    {
        self::handle(fn (PendingRequest $request) => $request->delete(self::getBillingKeyUrl($billingKey)));
    }

    /*
     * 결제됐는지 알 수 없는 실패인지. 답을 받지 못했거나(연결 실패), 토스나 카드사 오류(5xx), 같은 주문번호의 요청이 처리 중이거나 이미 처리됐으면(409, DUPLICATED_REQUEST_CODES) 결제됐을 수 있다.
     * 실패로 끝내지 않고 주문번호로 조회해서 정한다 (SubscriptionBilling::confirm)
     */
    public static function isResultUnknown(TossPaymentException $exception): bool
    {
        return $exception instanceof TossConnectionException
            || $exception->httpStatus >= 500
            || $exception->httpStatus === 409
            || in_array($exception->tossCode, self::DUPLICATED_REQUEST_CODES, true);
    }

    // 우리 쪽 설정 오류인지 (CONFIGURATION_ERROR_CODES, 401 인증 실패, 429 과도한 요청). 카드 거절에는 늘 토스 오류 코드가 있어서 코드가 없는 실패도 카드 거절로 보지 않는다
    public static function isConfigurationError(TossPaymentException $exception): bool
    {
        return in_array($exception->httpStatus, [401, 429], true)
            || $exception->tossCode === null
            || in_array($exception->tossCode, self::CONFIGURATION_ERROR_CODES, true);
    }

    // 카드사 이름. 토스 응답(Billing, Payment 객체)의 발급사 코드로 찾는다. 토스가 새로 더해 표에 없는 코드는 코드를 그대로 돌려준다
    public static function getCardCompany(array $tossObject): string
    {
        $issuerCode = $tossObject['card']['issuerCode'];

        return self::CARD_COMPANY_NAMES[$issuerCode] ?? $issuerCode;
    }

    // 토스가 일부를 가려서 준 카드 번호 (43301234****123*)
    public static function getCardNumber(array $tossObject): string
    {
        return $tossObject['card']['number'];
    }

    private static function getBillingKeyUrl(string $billingKey): string
    {
        // 빌링키에는 주소에서 뜻이 있는 글자(=, / 등)가 들어갈 수 있다
        return TossPayments::baseUrl() . '/billing/' . rawurlencode($billingKey);
    }

    private static function getSecretKey(): string
    {
        return config('services.toss_billing.secret_key');
    }

    private static function handle(\Closure $send, string $failedMessage = TossPayments::FAILED_MESSAGE, int $timeoutSeconds = TossPayments::TIMEOUT_SECONDS): array
    {
        return TossPayments::handle(self::getSecretKey(), $send, $failedMessage, $timeoutSeconds);
    }
}
