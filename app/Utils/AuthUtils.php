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

final class AuthUtils
{
    private const ACCOUNTS = [
        User::class => ['morph' => 'user', 'guard' => 'api', 'key' => 'user', 'resource' => UserResource::class, 'app_path' => ''],
        Trainer::class => ['morph' => 'trainer', 'guard' => 'trainer', 'key' => 'trainer', 'resource' => TrainerResource::class, 'app_path' => '/trainer'],
        Owner::class => ['morph' => 'owner', 'guard' => 'owner', 'key' => 'owner', 'resource' => OwnerResource::class],
        Admin::class => ['morph' => 'admin', 'guard' => 'admin', 'key' => 'admin', 'resource' => AdminResource::class],
    ];

    public static function getMorphMap(): array
    {
        return collect(self::ACCOUNTS)->mapWithKeys(fn (array $account, string $accountClass) => [$account['morph'] => $accountClass])->all();
    }

    public static function getGuard(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['guard'];
    }

    public static function getResponseKey(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['key'];
    }

    public static function makeResource(Authenticatable $account): JsonResource
    {
        return self::getAccountOf($account)['resource']::make($account);
    }

    public static function getAppPath(Authenticatable|string $account): string
    {
        return self::getAccountOf($account)['app_path'];
    }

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

    private static function getAccountOf(Authenticatable|string $account): array
    {
        return self::ACCOUNTS[is_string($account) ? $account : get_class($account)];
    }
}
