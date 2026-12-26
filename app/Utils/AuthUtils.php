<?php

namespace App\Utils;

use App\Http\Resources\AdminResource;
use App\Http\Resources\OwnerResource;
use App\Http\Resources\TrainerResource;
use App\Http\Resources\UserResource;
use App\Models\Admin;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;

// 계정 종류(회원 User, 트레이너 Trainer, 대표 Owner, 관리자 Admin)마다 다른 값과 요청 토큰의 계정
final class AuthUtils
{
    /*
     * 계정 종류마다 하나로 정하는 값. 계정 종류를 늘리면 여기 한 줄과 config/auth.php 의 가드를 더한다
     *   morph: morph 칸(*_type)에 넣는 값 (AppServiceProvider 의 enforceMorphMap)
     *   guard: 로그인 토큰을 만들고 읽는 가드 (config/auth.php)
     *   key, resource: 로그인 응답의 계정 키와 Resource, 다른 응답에 딸려 가는 계정(메시지 보낸 사람)의 Resource
     *   app_path: 알림 푸시를 누르면 열 앱 주소 앞부분. 대표는 푸시 없이 웹 알림 목록만 쓴다. 알림을 받지 않는 계정(관리자)은 두지 않는다
     */
    private const ACCOUNTS = [
        User::class => ['morph' => 'user', 'guard' => 'api', 'key' => 'user', 'resource' => UserResource::class, 'app_path' => ''],
        Trainer::class => ['morph' => 'trainer', 'guard' => 'trainer', 'key' => 'trainer', 'resource' => TrainerResource::class, 'app_path' => '/trainer'],
        Owner::class => ['morph' => 'owner', 'guard' => 'owner', 'key' => 'owner', 'resource' => OwnerResource::class, 'app_path' => '/owner'],
        Admin::class => ['morph' => 'admin', 'guard' => 'admin', 'key' => 'admin', 'resource' => AdminResource::class],
    ];

    // 계정 morph 값 => 모델 (AppServiceProvider 가 enforceMorphMap 에 넣는다)
    public static function getMorphMap(): array
    {
        return collect(self::ACCOUNTS)->mapWithKeys(fn (array $account, string $accountClass) => [$account['morph'] => $accountClass])->all();
    }

    // 계정(모델이나 클래스 이름)의 가드
    public static function getGuard(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['guard'];
    }

    // 로그인 응답의 계정 키 (user, trainer, owner, admin)
    public static function getResponseKey(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['key'];
    }

    // 계정 종류의 Resource 로 감싼 계정
    public static function makeResource(Authenticatable $account): JsonResource
    {
        return self::getAccountOf($account)['resource']::make($account);
    }

    // 알림 푸시가 열 앱 주소 앞부분. 알림을 받지 않는 계정 종류면 예외가 난다
    public static function getAppPath(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['app_path'];
    }

    /*
     * 요청 토큰의 계정. 가드 미들웨어를 거치지 않는 곳(요청 횟수 제한, 오류 기록)에서 쓴다.
     * 기본 가드(api)는 회원 토큰만 읽어 트레이너, 대표, 관리자 토큰이면 비어 있으므로 계정 종류의 가드를 차례로 본다.
     * 토큰에 모델이 적혀 있어(lock_subject) 한 토큰은 한 가드에서만 계정이 나온다
     */
    public static function getAccount(): (Authenticatable&Model)|null
    {
        foreach (self::ACCOUNTS as $account) {
            $authenticated = auth($account['guard'])->user();

            if ($authenticated) {
                return $authenticated;
            }
        }

        return null;
    }

    // 표에 없는 계정 종류면 예외가 난다 (Undefined array key)
    private static function getAccountOf(Authenticatable|string $account): array
    {
        return self::ACCOUNTS[is_string($account) ? $account : get_class($account)];
    }
}
