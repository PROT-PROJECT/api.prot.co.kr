<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class TossPayments
{
    const BASE_URL = 'https://api.tosspayments.com/v1';

    const TIMEOUT_SECONDS = 30;

    const CONNECTION_FAILED_MESSAGE = '결제사에 연결하지 못했습니다. 잠시 뒤 다시 시도해주세요.';

    const FAILED_MESSAGE = '결제를 처리하지 못했습니다.';

    const FIND_FAILED_MESSAGE = '토스페이먼츠에서 결제 정보를 조회하지 못했습니다. 잠시 뒤 다시 시도해주세요.';

    const DONE_STATUS = 'DONE';

    const ENDED_STATUSES = ['CANCELED', 'PARTIAL_CANCELED', 'ABORTED', 'EXPIRED'];

    const WAITING_STATUSES = ['READY', 'IN_PROGRESS'];

    const PAYMENT_METHODS = [
        '카드' => PaymentMethod::CARD,
        '계좌이체' => PaymentMethod::TRANSFER,
        '간편결제' => PaymentMethod::EASY_PAY,
    ];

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

    public static function confirm(string $secretKey, string $paymentKey, string $orderId, int $amount): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => "confirm-{$orderId}"])
            ->post(self::BASE_URL . '/payments/confirm', [
                'paymentKey' => $paymentKey,
                'orderId' => $orderId,
                'amount' => $amount,
            ]));
    }

    public static function find(string $secretKey, string $paymentKey): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request->get(self::BASE_URL . "/payments/{$paymentKey}"), self::FIND_FAILED_MESSAGE);
    }

    public static function cancel(string $secretKey, string $paymentKey, string $cancelReason, ?int $cancelAmount = null): array
    {
        return self::handle($secretKey, fn (PendingRequest $request) => $request
            ->withHeaders(['Idempotency-Key' => "cancel-{$paymentKey}"])
            ->post(self::BASE_URL . "/payments/{$paymentKey}/cancel", [
                'cancelReason' => $cancelReason,
                ...($cancelAmount === null ? [] : ['cancelAmount' => $cancelAmount]),
            ]));
    }

    public static function getPaymentMethod(array $tossPayment): ?string
    {
        return self::PAYMENT_METHODS[$tossPayment['method'] ?? ''] ?? null;
    }

    public static function getBankName(array $tossPayment): ?string
    {
        $bankCode = data_get($tossPayment, 'transfer.bankCode');

        return $bankCode === null ? null : self::BANK_NAMES[$bankCode] ?? $bankCode;
    }

    public static function handle(string $secretKey, \Closure $send, string $failedMessage = self::FAILED_MESSAGE, int $timeoutSeconds = self::TIMEOUT_SECONDS): array
    {
        try {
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
