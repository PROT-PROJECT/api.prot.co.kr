<?php

namespace App\Services;

use Google\Client as GoogleClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class Fcm
{
    const ACCESS_TOKEN_CACHE_KEY = 'fcm_access_token';

    const ACCESS_TOKEN_CACHE_MINUTES = 50;

    const MESSAGING_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function send(string $token, string $title, string $body, string $url, ?int $notificationId = null, ?int $centerId = null): bool
    {
        $credentials = $this->getCredentials();

        $response = Http::withToken($this->getAccessToken($credentials))
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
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

        if ($response->status() === 401) {
            Cache::forget(self::ACCESS_TOKEN_CACHE_KEY);
        }

        $response->throw();

        return true;
    }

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
