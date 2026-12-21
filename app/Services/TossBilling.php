<?php

namespace App\Services;

use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use Illuminate\Http\Client\PendingRequest;

class TossBilling
{
    const CHARGE_TIMEOUT_SECONDS = 70;

    const ISSUE_FAILED_MESSAGE = '카드를 등록하지 못했습니다.';

    const INVALID_BILLING_KEY_CODE = 'INVALID_BILL_KEY_REQUEST';

    const DUPLICATED_REQUEST_CODES = [
        'DUPLICATED_ORDER_ID', 'DUPLICATED_REQUEST', 'ALREADY_PROCESSING_REQUEST', 'ALREADY_PROCESSED_PAYMENT', 'ALREADY_COMPLETED_PAYMENT',
    ];

    const CONFIGURATION_ERROR_CODES = [
        'INVALID_API_KEY', 'UNAUTHORIZED_KEY', 'INCORRECT_BASIC_AUTH_FORMAT', 'API_KEY_ACCESS_DENIED', 'API_VERSION_UPDATE_NEEDED',
        'NOT_FOUND', 'NOT_FOUND_HTTP_METHOD', 'NOT_FOUND_MERCHANT', 'NOT_FOUND_MERCHANT_INTEGRATION', 'NOT_FOUND_TERMINAL_ID',
        'FORBIDDEN_REQUEST', 'FORBIDDEN_CONSECUTIVE_REQUEST', 'MAINTAINED_METHOD',
        'NOT_SUPPORTED_METHOD', 'NOT_SUPPORTED_PROCESS',
        'INVALID_REQUEST', 'INVALID_REQUIRED_PARAM', 'INVALID_IDEMPOTENCY_KEY', 'NOT_MATCHES_CUSTOMER_KEY', 'INVALID_CUSTOMER_KEY',
        'INVALID_ORDER_ID', 'INVALID_ORDER_NAME', 'REQUIRED_AMOUNT', 'BELOW_MINIMUM_AMOUNT', 'BELOW_ZERO_AMOUNT',
    ];

    const CARD_COMPANY_NAMES = [
        '3K' => '기업BC카드', '46' => '광주은행', '71' => '롯데카드', '30' => '한국산업은행', '31' => 'BC카드',
        '51' => '삼성카드', '38' => '새마을금고', '41' => '신한카드', '62' => '신협', '36' => '씨티카드',
        '33' => '우리BC카드', 'W1' => '우리카드', '37' => '우체국예금보험', '39' => '저축은행중앙회', '35' => '전북은행',
        '42' => '제주은행', '15' => '카카오뱅크', '3A' => '케이뱅크', '24' => '토스뱅크', '21' => '하나카드',
        '61' => '현대카드', '11' => 'KB국민카드', '91' => 'NH농협카드', '34' => 'Sh수협은행',
        '6D' => '다이너스 클럽', '4M' => '마스터카드', '3C' => '유니온페이', '7A' => '아메리칸 익스프레스', '4J' => 'JCB', '4V' => 'VISA',
    ];

    public static function isEnabled(): bool
    {
        return filled(config('services.toss_billing.secret_key'));
    }

    public static function issue(string $authKey, string $customerKey): array
    {
        return self::handle(fn (PendingRequest $request) => $request->post(TossPayments::BASE_URL . '/billing/authorizations/issue', [
            'authKey' => $authKey,
            'customerKey' => $customerKey,
        ]), self::ISSUE_FAILED_MESSAGE);
    }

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

    public static function findByOrderId(string $orderId): ?array
    {
        try {
            return self::handle(fn (PendingRequest $request) => $request->get(TossPayments::BASE_URL . "/payments/orders/{$orderId}"), TossPayments::FIND_FAILED_MESSAGE);
        } catch (TossPaymentException $exception) {
            if ($exception->httpStatus === 404) {
                return null;
            }

            throw $exception;
        }
    }

    public static function cancel(string $paymentKey, string $cancelReason, int $cancelAmount): array
    {
        return TossPayments::cancel(self::getSecretKey(), $paymentKey, $cancelReason, $cancelAmount);
    }

    public static function delete(string $billingKey): void
    {
        self::handle(fn (PendingRequest $request) => $request->delete(self::getBillingKeyUrl($billingKey)));
    }

    public static function isResultUnknown(TossPaymentException $exception): bool
    {
        return $exception instanceof TossConnectionException
            || $exception->httpStatus >= 500
            || $exception->httpStatus === 409
            || in_array($exception->tossCode, self::DUPLICATED_REQUEST_CODES, true);
    }

    public static function isConfigurationError(TossPaymentException $exception): bool
    {
        return in_array($exception->httpStatus, [401, 429], true)
            || $exception->tossCode === null
            || in_array($exception->tossCode, self::CONFIGURATION_ERROR_CODES, true);
    }

    public static function getCardCompany(array $tossObject): string
    {
        $issuerCode = $tossObject['card']['issuerCode'];

        return self::CARD_COMPANY_NAMES[$issuerCode] ?? $issuerCode;
    }

    public static function getCardNumber(array $tossObject): string
    {
        return $tossObject['card']['number'];
    }

    private static function getBillingKeyUrl(string $billingKey): string
    {
        return TossPayments::BASE_URL . '/billing/' . rawurlencode($billingKey);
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
