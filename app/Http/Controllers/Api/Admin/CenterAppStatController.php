<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ClientPlatform;
use App\Enums\DeviceOs;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\CenterAppStatRequest;
use App\Http\Resources\CenterAppStatResource;
use App\Models\AppInstall;
use App\Models\User;
use App\Models\CenterUser;
use App\Models\AppInstallClick;
use App\Models\Center;
use App\Services\CenterAppStats;
use Illuminate\Database\Eloquent\Builder;

class CenterAppStatController extends ApiController
{
    const ORDER_COLUMNS = ['name', 'linked_member_count', 'app_member_count', 'web_member_count', 'check_in_count', 'pt_booking_count', 'install_click_count'];

    public function index(CenterAppStatRequest $request)
    {
        $query = CenterAppStats::addCountColumns(Center::query(), $request->integer('period'))
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where(function (Builder $wordQuery) use ($request) {
                    $wordQuery->where('name', 'like', '%' . $request->word . '%')
                        ->orWhere('code', 'like', '%' . $request->word . '%');
                });
            });

        $memberCountOrders = collect(['app_member_count', 'web_member_count'])->mapWithKeys(fn (string $column) => [$column => CenterAppStats::getMemberCountOrder($column)])->all();

        $this->sortByRequest($query, $request, fn (Builder $defaultQuery) => $defaultQuery->orderByDesc($memberCountOrders['app_member_count'])->orderBy('centers.id'), $memberCountOrders);

        return CenterAppStatResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function summary(CenterAppStatRequest $request)
    {
        $days = $request->integer('period');
        $startedAt = CenterAppStats::getStartedOn($days)->format('Y-m-d H:i:s');

        $clicks = AppInstallClick::query()->where('created_at', '>=', $startedAt);
        $clickCounts = $clicks->clone()->groupBy('device_os')->selectRaw('device_os, count(*) as click_count')->pluck('click_count', 'device_os');
        $installCounts = AppInstall::query()->where('created_at', '>=', $startedAt)
            ->groupBy('platform')->selectRaw('platform, count(*) as install_count')->pluck('install_count', 'platform');
        // 회원가입과 헬스장 연동은 유입 경로를 남기지 않아 수만 센다. 탈퇴한 계정은 뺀다
        $linkCounts = CenterUser::query()->whereNotNull('user_id')->where('linked_at', '>=', $startedAt)
            ->groupBy('center_id')->selectRaw('center_id, count(*) as link_count')->orderBy('center_id')->pluck('link_count', 'center_id');

        return $this->success([
            'started_on' => CenterAppStats::getStartedOn($days)->toDateString(),
            'ended_on' => today()->toDateString(),
            'install_click' => [
                'total_count' => (int) $clickCounts->sum(),
                'unattributed_count' => $clicks->clone()->whereDoesntHave('center')->count(),
                'ios_count' => (int) ($clickCounts[DeviceOs::IOS] ?? 0),
                'android_count' => (int) ($clickCounts[DeviceOs::ANDROID] ?? 0),
                'other_count' => (int) ($clickCounts[DeviceOs::OTHER] ?? 0),
            ],
            'app_install' => [
                'total_count' => (int) $installCounts->sum(),
                'ios_count' => (int) ($installCounts[ClientPlatform::IOS] ?? 0),
                'android_count' => (int) ($installCounts[ClientPlatform::ANDROID] ?? 0),
                'today_count' => AppInstall::query()->where('created_at', '>=', today()->format('Y-m-d H:i:s'))->count(),
            ],
            'sign_up' => ['total_count' => User::query()->where('created_at', '>=', $startedAt)->count()],
            'center_link' => [
                'total_count' => (int) $linkCounts->sum(),
                'by_center' => $linkCounts->map(fn ($count, $centerId) => ['center_id' => (int) $centerId, 'count' => (int) $count])->values(),
            ],
        ]);
    }
}
