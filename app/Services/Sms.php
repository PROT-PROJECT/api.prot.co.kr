<?php

namespace App\Services;

use App\Exceptions\SmsException;
use App\Utils\Environment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/*
 * 문자 발송. 네이버 클라우드 SENS SMS API v2 로 보낸다 (정해야할것 00-11). 휴대폰 인증번호와 대표 웹 일괄 연동 요청(앱 설치 안내)이 쓴다.
 * SENS 가 끝나서 업체를 바꿀 때는 .env 에 SMS_PROVIDER=solapi 와 SOLAPI_API_KEY, SOLAPI_API_SECRET, SOLAPI_FROM 을 넣는다 (기본은 sens).
 * 인증키, 서비스 아이디, 발신번호는 .env 의 NCP_ACCESS_KEY, NCP_SECRET_KEY, NCP_SENS_SERVICE_ID, NCP_SENS_FROM 이다. 발신번호는 SENS 콘솔에 등록한 번호만 쓸 수 있다.
 * 운영서버는 모든 번호에 보낸다. 로컬과 개발서버는 설정이 있어도 보내지 않고 기록만 남긴다 (개발서버 시드 번호는 실제 번호가 아니다, 사용자 지시 12-10).
 *   시험 번호(SMS_TEST_CONTACTS)만은 로컬과 개발서버에서도 보낸다 (사용자 지시 12-29).
 * 보낼 번호가 있는데 설정이 없으면 오류를 낸다.
 * SENS 가 실패로 답하거나 연결하지 못하면 SmsException 을 던진다.
 * 테스트는 컨테이너의 이 클래스를 가짜로 바꿔 받은 번호와 글을 본다
 */
class Sms
{
    const BASE_URL = 'https://sens.apigw.ntruss.com';

    const SOLAPI_URL = 'https://api.solapi.com';

    const TIMEOUT_SECONDS = 5;

    // SENS 한 번에 보낼 수 있는 받는 번호 수
    const MAX_RECIPIENTS_PER_REQUEST = 100;

    // SENS 가 글을 보내는 인코딩
    const ENCODING = 'EUC-KR';

    // SMS 로 보낼 수 있는 글 길이 (EUC-KR 바이트). 넘으면 LMS(2,000 바이트까지)로 보낸다
    const SMS_MAX_BYTES = 90;

    const FAILED_MESSAGE = '문자를 보내지 못했습니다. 잠시 후 다시 시도해주세요.';

    // 이 번호에 실제 문자를 보내는지. 운영은 모든 번호, 로컬과 개발서버는 시험 번호(config services.sens.test_contacts)만
    public static function reaches(string $contact): bool
    {
        return Environment::isProd() || in_array($contact, config('services.sens.test_contacts', []), true);
    }

    // contacts: 하이픈 없는 휴대폰 번호 목록. 같은 글을 모두에게 보낸다
    public function send(array $contacts, string $message): void
    {
        $recipients = array_filter($contacts, self::reaches(...));

        if (count($recipients) < count($contacts)) {
            Log::info('운영서버가 아니라 문자를 보내지 않았습니다.', ['recipients' => count($contacts) - count($recipients), 'message' => $message]);
        }

        if (!$recipients) {
            return;
        }

        if (config('services.sms_provider') === 'solapi') {
            $this->sendBySolapi(array_values($recipients), self::removeUnsupportedCharacters($message));

            return;
        }

        $accessKey = config('services.sens.access_key');
        $secretKey = config('services.sens.secret_key');
        $serviceId = config('services.sens.service_id');
        $from = config('services.sens.from');

        if (!$accessKey || !$secretKey || !$serviceId || !$from) {
            throw new RuntimeException('문자 발송 설정(NCP_ACCESS_KEY, NCP_SECRET_KEY, NCP_SENS_SERVICE_ID, NCP_SENS_FROM)이 없습니다.');
        }

        $content = self::removeUnsupportedCharacters($message);
        $type = strlen(mb_convert_encoding($content, self::ENCODING, 'UTF-8')) > self::SMS_MAX_BYTES ? 'LMS' : 'SMS';
        $path = "/sms/v2/services/{$serviceId}/messages";

        collect($recipients)
            ->chunk(self::MAX_RECIPIENTS_PER_REQUEST)
            ->each(function ($chunkedContacts) use ($accessKey, $secretKey, $from, $content, $type, $path) {
                $timestamp = (string) now()->getTimestampMs();

                try {
                    $response = Http::timeout(self::TIMEOUT_SECONDS)
                        ->withHeaders([
                            'x-ncp-apigw-timestamp' => $timestamp,
                            'x-ncp-iam-access-key' => $accessKey,
                            'x-ncp-apigw-signature-v2' => self::makeSignature('POST', $path, $timestamp, $accessKey, $secretKey),
                        ])
                        ->asJson()
                        ->post(self::BASE_URL . $path, [
                            'type' => $type,
                            'contentType' => 'COMM',
                            'countryCode' => '82',
                            'from' => $from,
                            'content' => $content,
                            'messages' => $chunkedContacts->map(fn (string $contact) => ['to' => $contact])->values()->all(),
                        ]);
                } catch (ConnectionException $exception) {
                    Log::warning('SENS 문자 발송 연결 실패: ' . $exception->getMessage());

                    throw new SmsException(self::FAILED_MESSAGE);
                }

                if (!$response->successful() || $response->json('statusName') !== 'success') {
                    Log::warning('SENS 문자 발송 실패', ['status' => $response->status(), 'body' => $response->body()]);

                    throw new SmsException(self::FAILED_MESSAGE);
                }
            });
    }

    // 솔라피 POST /messages/v4/send-many/fast. 인증은 "날짜+임의 글자"를 API Secret 으로 HmacSHA256 한 값이다. SMS, LMS 는 솔라피가 글 길이로 정한다
    private function sendBySolapi(array $contacts, string $content): void
    {
        $apiKey = config('services.solapi.api_key');
        $apiSecret = config('services.solapi.api_secret');
        $from = config('services.solapi.from');

        if (!$apiKey || !$apiSecret || !$from) {
            throw new RuntimeException('문자 발송 설정(SOLAPI_API_KEY, SOLAPI_API_SECRET, SOLAPI_FROM)이 없습니다.');
        }

        foreach (array_chunk($contacts, self::MAX_RECIPIENTS_PER_REQUEST) as $chunkedContacts) {
            $date = now()->toIso8601String();
            $salt = bin2hex(random_bytes(16));
            $signature = hash_hmac('sha256', $date . $salt, $apiSecret);

            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withHeaders(['Authorization' => "HMAC-SHA256 apiKey={$apiKey}, date={$date}, salt={$salt}, signature={$signature}"])
                    ->asJson()
                    ->post(self::SOLAPI_URL . '/messages/v4/send-many/fast', [
                        'messages' => array_map(fn (string $contact) => ['to' => $contact, 'from' => $from, 'text' => $content], $chunkedContacts),
                    ]);
            } catch (ConnectionException $exception) {
                Log::warning('솔라피 문자 발송 연결 실패: ' . $exception->getMessage());

                throw new SmsException(self::FAILED_MESSAGE);
            }

            // 일부 번호만 실패한 것은 성공으로 본다 (전부 접수하지 못했을 때만 실패)
            $isAllFailed = $response->json('failedMessageList') && $response->json('groupInfo.count.total') === $response->json('groupInfo.count.registeredFailed');

            if (!$response->successful() || $isAllFailed) {
                Log::warning('솔라피 문자 발송 실패', ['status' => $response->status(), 'body' => $response->body()]);

                throw new SmsException(self::FAILED_MESSAGE);
            }
        }
    }

    // 요청 서명. "메서드 주소(쿼리 포함)\n타임스탬프\n액세스 키" 를 시크릿 키로 HmacSHA256 한 뒤 Base64 로 바꾼다 (Ncloud API 시그니처 생성)
    private static function makeSignature(string $method, string $path, string $timestamp, string $accessKey, string $secretKey): string
    {
        return base64_encode(hash_hmac('sha256', "{$method} {$path}\n{$timestamp}\n{$accessKey}", $secretKey, true));
    }

    // SENS 는 EUC-KR 로 보내서 EUC-KR 에 없는 글자(이모지 등)가 있으면 발송 전체가 실패한다. 센터 이름처럼 사용자가 넣은 글이 들어가므로 그런 글자는 ? 로 바꾼다
    //   CP949 에만 있는 확장 한글(똠, 햏 등)도 EUC-KR 에 없어 바꾼다
    private static function removeUnsupportedCharacters(string $message): string
    {
        return mb_convert_encoding(mb_convert_encoding($message, self::ENCODING, 'UTF-8'), 'UTF-8', self::ENCODING);
    }
}
