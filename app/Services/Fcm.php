<?php

namespace App\Services;

use Google\Client as GoogleClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/*
 * FCM HTTP v1 기기 푸시 (정해야할것 15-F1). Android, iOS 모두 FCM 토큰으로 보낸다 (iOS 는 Firebase 에 APNs 키를 올린다).
 * 서비스 계정 키 파일 경로는 .env FIREBASE_CREDENTIALS (저장소 루트 기준)
 */
class Fcm
{
    const ACCESS_TOKEN_CACHE_KEY = 'fcm_access_token';

    // 접근 토큰은 1시간 유효하다. 공지 하나에 푸시가 수백 건이라 보낼 때마다 받지 않고 만료 전까지 둔다
    const ACCESS_TOKEN_CACHE_MINUTES = 50;

    const MESSAGING_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /*
     * 기기 하나에 보낸다. 보냈으면 true, FCM 이 없어진 토큰이라고 답하면 false (부르는 곳이 토큰을 지운다).
     * 그 밖의 실패는 예외를 그대로 던진다 (큐 잡이 실패해 다시 돌거나 failed_jobs 에 남는다).
     * $notificationId 는 알림 화면에 남긴 알림이다 (메시지처럼 남기지 않는 알림은 null)
     * $centerId 는 그 화면을 열기 전에 트레이너앱이 고를 지금 센터다 (NotificationType::getCenterId, 고르지 않는 알림은 null)
     */
    public function send(string $token, string $title, string $body, string $url, ?int $notificationId = null, ?int $centerId = null): bool
    {
        $credentials = $this->getCredentials();

        $response = Http::withToken($this->getAccessToken($credentials))
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                'message' => [
                    'token' => $token,
                    // 제목이 없는 알림(메시지)은 내용만 보낸다
                    'notification' => array_filter(['title' => $title, 'body' => $body], fn (string $text) => $text !== ''),
                    // 푸시를 누르면 앱이 웹뷰를 이 주소로 옮기고, 알림 화면에 남긴 알림이면 그 알림을 읽음으로 바꾼다 (FCM data 값은 글자다)
                    // 트레이너의 지금 센터만 여는 화면이면 그 센터(center_id)를 실어, 지금 센터가 다르면 앱이 그 센터로 고른 뒤 옮긴다
                    'data' => [
                        'url' => $url,
                        ...($notificationId === null ? [] : ['notification_id' => (string) $notificationId]),
                        ...($centerId === null ? [] : ['center_id' => (string) $centerId]),
                    ],
                    'android' => [
                        'priority' => 'HIGH',
                        'notification' => [
                            'channel_id' => 'default',
                            'icon' => 'ic_notification',
                            'visibility' => 'PUBLIC',
                        ],
                    ],
                    // 아이폰은 소리를 실어 보내지 않으면 소리 없이 알림만 띄운다. 기기에 정한 기본 알림음으로 울린다 (안드로이드는 앱이 만든 알림 채널의 소리로 울린다)
                    'apns' => [
                        'payload' => [
                            'aps' => [
                                'sound' => 'default',
                            ],
                        ],
                    ],
                ],
            ]);

        if ($this->isTokenGone($response)) {
            return false;
        }

        // 캐시한 접근 토큰이 만료됐거나 취소됐다. 지우고 예외를 던져 큐 재시도가 새 토큰으로 보내게 한다
        if ($response->status() === 401) {
            Cache::forget(self::ACCESS_TOKEN_CACHE_KEY);
        }

        $response->throw();

        return true;
    }

    /*
     * 앱 삭제, 토큰 만료로 없어진 토큰 (404 UNREGISTERED), 잘못된 토큰 (400 INVALID_ARGUMENT).
     * INVALID_ARGUMENT 는 보낸 내용이 잘못돼도 오지만 이 서비스의 내용은 모양이 정해져 있고 길이를 알림 칸 길이로 잘라 보내서 토큰 오류로 본다
     * (FCM 문서 Manage tokens: 내용이 올바르면 두 응답 모두 그 토큰을 지워도 된다)
     */
    private function isTokenGone(Response $response): bool
    {
        $errorCodes = collect($response->json('error.details', []))
            ->where('@type', 'type.googleapis.com/google.firebase.fcm.v1.FcmError')
            ->pluck('errorCode');

        return ($response->status() === 404 && $errorCodes->contains('UNREGISTERED'))
            || ($response->status() === 400 && $errorCodes->contains('INVALID_ARGUMENT'));
    }

    private function getCredentials(): array
    {
        $path = config('services.fcm.credentials');

        if (blank($path)) {
            throw new RuntimeException('FIREBASE_CREDENTIALS 에 Firebase 서비스 계정 키 파일 경로가 없습니다.');
        }

        return json_decode(file_get_contents(base_path($path)), true, flags: JSON_THROW_ON_ERROR);
    }

    private function getAccessToken(array $credentials): string
    {
        return Cache::remember(self::ACCESS_TOKEN_CACHE_KEY, now()->addMinutes(self::ACCESS_TOKEN_CACHE_MINUTES), function () use ($credentials) {
            $client = new GoogleClient();
            $client->setAuthConfig($credentials);
            $client->addScope(self::MESSAGING_SCOPE);

            $token = $client->fetchAccessTokenWithAssertion();

            if (!isset($token['access_token'])) {
                throw new RuntimeException('FCM 접근 토큰을 받지 못했습니다. ' . json_encode($token, JSON_UNESCAPED_UNICODE));
            }

            return $token['access_token'];
        });
    }
}
