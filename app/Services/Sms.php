<?php

namespace App\Services;

use App\Exceptions\SmsException;
use App\Utils\Environment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class Sms
{
    const BASE_URL = 'https://sens.apigw.ntruss.com';

    const TIMEOUT_SECONDS = 5;

    const MAX_RECIPIENTS_PER_REQUEST = 100;

    const ENCODING = 'EUC-KR';

    const SMS_MAX_BYTES = 90;

    const FAILED_MESSAGE = '문자를 보내지 못했습니다. 잠시 후 다시 시도해주세요.';

    public function send(array $contacts, string $message): void
    {
        if (!Environment::isProd()) {
            Log::info('운영서버가 아니라 문자를 보내지 않았습니다.', ['recipients' => count($contacts), 'message' => $message]);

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

        collect($contacts)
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

    private static function makeSignature(string $method, string $path, string $timestamp, string $accessKey, string $secretKey): string
    {
        return base64_encode(hash_hmac('sha256', "{$method} {$path}\n{$timestamp}\n{$accessKey}", $secretKey, true));
    }

    private static function removeUnsupportedCharacters(string $message): string
    {
        return mb_convert_encoding(mb_convert_encoding($message, self::ENCODING, 'UTF-8'), 'UTF-8', self::ENCODING);
    }
}
