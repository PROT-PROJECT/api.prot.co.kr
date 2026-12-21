<?php

namespace App\Services;

use App\Enums\ClientPlatform;
use App\Enums\DeviceOs;
use App\Models\AppInstallClick;
use App\Models\CenterAppUsage;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\PtBooking;
use Carbon\Carbon;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CenterAppStats
{
    const PERIOD_DAYS = [7, 30];

    const MIN_MEMBER_COUNT = 5;

    const KEEP_DAYS = 30;

    public static function getStartedOn(int $days): Carbon
    {
        return today()->subDays($days - 1);
    }

    public static function addCountColumns(Builder $centerQuery, int $days): Builder
    {
        $startedOn = self::getStartedOn($days);
        $startedAt = $startedOn->format('Y-m-d H:i:s');

        return $centerQuery->addSelect([
            'linked_member_count' => CenterUser::query()->whereLinkedAt(now())->whereColumn('center_users.center_id', 'centers.id')->selectRaw('count(*)'),
            'app_member_count' => self::memberCountQuery($startedOn, ClientPlatform::getAppValues()),
            'web_member_count' => self::memberCountQuery($startedOn, [ClientPlatform::WEB]),
            'check_in_count' => CheckIn::query()->whereColumn('check_ins.center_id', 'centers.id')->where('checked_in_on', '>=', $startedOn->toDateString())->selectRaw('count(*)'),
            'pt_booking_count' => PtBooking::query()->whereColumn('pt_bookings.center_id', 'centers.id')->where('created_at', '>=', $startedAt)->selectRaw('count(*)'),
            'install_click_count' => self::installClickCountQuery($startedAt),
            'ios_install_click_count' => self::installClickCountQuery($startedAt, DeviceOs::IOS),
            'android_install_click_count' => self::installClickCountQuery($startedAt, DeviceOs::ANDROID),
            'other_install_click_count' => self::installClickCountQuery($startedAt, DeviceOs::OTHER),
        ]);
    }

    public static function getPruneBefore(): Carbon
    {
        return today()->subDays(self::KEEP_DAYS);
    }

    public static function limitMemberCount(int $count): ?int
    {
        return $count > 0 && $count < self::MIN_MEMBER_COUNT ? null : $count;
    }

    public static function getMemberCountOrder(string $column): Expression
    {
        return DB::raw("case when {$column} >= " . self::MIN_MEMBER_COUNT . " then {$column} when {$column} > 0 then 1 else 0 end");
    }

    private static function memberCountQuery(Carbon $startedOn, array $platforms): Builder
    {
        return CenterAppUsage::query()
            ->join('center_users', 'center_users.id', '=', 'center_app_usages.center_user_id')
            ->whereColumn('center_app_usages.center_id', 'centers.id')
            ->whereIn('center_app_usages.platform', $platforms)
            ->where('center_app_usages.used_on', '>=', $startedOn->toDateString())
            ->selectRaw('count(distinct center_users.user_id)');
    }

    private static function installClickCountQuery(string $startedAt, ?string $deviceOs = null): Builder
    {
        return AppInstallClick::query()
            ->whereColumn('app_install_clicks.center_id', 'centers.id')
            ->where('created_at', '>=', $startedAt)
            ->when($deviceOs !== null, fn (Builder $osQuery) => $osQuery->where('device_os', $deviceOs))
            ->selectRaw('count(*)');
    }
}
