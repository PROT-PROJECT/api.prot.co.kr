<?php

namespace App\Traits;

use App\Models\Center;
use App\Models\Owner;

/*
 * 지금 센터(center_id)가 있는 계정 (회원 User, 트레이너 Trainer, 대표 Owner). 00 공통 규칙 지금 센터.
 * 지금 센터로 일하는 API 는 getCurrentCenter 로 읽는다 (ApiController::getCurrentCenterOrFail).
 * 지금 센터는 화면이 보낸 센터(요청 헤더 X-Center-Id)이고, 보내지 않으면 계정에 저장된 center_id 다. 저장된 값은 로그인하거나 화면을 새로 열 때 처음 보여 줄 센터다.
 * 다른 탭이나 다른 기기에서 지금 센터를 바꿔도 보던 화면은 보던 센터로 일한다 (대표 웹 두 탭에서 한쪽 저장이 다른 지점을 덮던 문제)
 */
trait HasCurrentCenter
{
    // 이 계정이 지금 센터로 쓸 수 있는 센터인지. 지워지지 않은 센터만 넘어온다
    abstract public function canUseCenter(Center $center): bool;

    // canUseCenterId 로 확인한 센터 (센터 id => 쓸 수 있는지)
    private array $checkedCenterUses = [];

    // 그 id 의 센터가 지워지지 않았고 이 계정이 지금 센터로 쓸 수 있는지 (canUseCenter).
    // 알림 목록처럼 한 계정 행으로 여러 센터를 물을 때 같은 센터는 한 번만 조회한다
    public function canUseCenterId(int $centerId): bool
    {
        if (!array_key_exists($centerId, $this->checkedCenterUses)) {
            $center = Center::query()->find($centerId);
            $this->checkedCenterUses[$centerId] = $center !== null && $this->canUseCenter($center);
        }

        return $this->checkedCenterUses[$centerId];
    }

    // 지금 센터. 지운 센터도 이름이 보이게 withTrashed 다
    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    /*
     * 화면이 보낸 센터 id. 이 계정으로 로그인한 요청일 때만 읽는다 (다른 계정 행에 요청의 센터를 쓰지 않는다).
     * 보내지 않았거나 지금 센터를 바꾸는 요청(ignoreRequestedCenter)이면 null, 1 이상의 정수가 아니면 0 (어느 센터도 아니다)
     */
    public function getRequestedCenterId(): ?int
    {
        $headerValue = request()->header(Center::REQUEST_HEADER);

        if ($headerValue === null || $headerValue === '' || request()->attributes->get('ignores_requested_center') || !$this->is(auth()->user())) {
            return null;
        }

        $centerId = filter_var($headerValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $centerId === false ? 0 : $centerId;
    }

    // 지금 센터 id. 화면이 보낸 센터, 보내지 않았으면 저장된 지금 센터다. 쓸 수 있는 센터인지는 보지 않는다 (getCurrentCenter)
    public function getCurrentCenterId(): ?int
    {
        return $this->getRequestedCenterId() ?? $this->center_id;
    }

    // 지워지지 않았고 이 계정이 쓸 수 있는 지금 센터. 아니면 null (회원과 트레이너는 이용요금 결제가 끝난 센터도 쓸 수 없다)
    public function getCurrentCenter(): ?Center
    {
        $centerId = $this->getCurrentCenterId();

        if ($centerId === null) {
            return null;
        }

        $center = Center::query()->find($centerId);

        return $center && $this->canUseCenter($center) ? $center : null;
    }

    /*
     * 지금 센터를 바꾸는 요청(센터 고르기)에서 부른다. 이 요청의 나머지는 화면이 보낸 예전 센터 대신 새로 저장한 지금 센터로 일하고 응답한다
     */
    public function ignoreRequestedCenter(): static
    {
        request()->attributes->set('ignores_requested_center', true);

        return $this;
    }

    /*
     * 계정 응답(내 정보, 로그인, 센터 고르기, 닉네임 저장)의 지금 센터 id. 앱과 대표 웹은 저장된 내 정보를 이 값으로 맞추고 이 값을 다시 보낸다.
     * 회원과 트레이너의 본인 응답에서 그 센터의 이용이 끝났으면 null 이다 (getUnavailableCenter). 저장된 값은 바꾸지 않아 대표가 다시 결제하면 그 센터로 돌아온다
     */
    public function getRespondedCenterId(): ?int
    {
        return $this->getUnavailableCenter() === null ? $this->getViewingCenterId() : null;
    }

    /*
     * 본인 응답의 지금 센터가 이용요금 결제가 끝나 이용할 수 없는 센터면 그 센터, 아니면 null (고객 답 12-14, Center::isUsable).
     * 대표는 이용할 수 없는 센터를 지금 센터로 두고 요금을 결제하고, 남이 보는 계정 행은 저장된 값 그대로라 null 이다. 지운 센터도 null 이다
     */
    public function getUnavailableCenter(): ?Center
    {
        $centerId = $this instanceof Owner || !$this->is(auth()->user()) ? null : $this->getViewingCenterId();

        if ($centerId === null) {
            return null;
        }

        // 한 응답에 내 계정 행이 여러 번 들어가도(메시지 보낸 사람 등) 한 번만 확인한다
        $cacheKey = "unavailable_center:{$centerId}";

        if (!request()->attributes->has($cacheKey)) {
            $center = Center::query()->find($centerId);
            request()->attributes->set($cacheKey, $center?->isUsable() === false ? $center : null);
        }

        return request()->attributes->get($cacheKey);
    }

    /*
     * 화면이 보고 있을 센터 id. 화면이 보낸 센터를 쓸 수 있으면 그 센터를 돌려줘 다른 탭, 기기에서 바꾼 센터로 끌려가지 않게 하고,
     * 쓸 수 없으면(퇴사 처리, 명부 행 삭제, 센터 삭제, 이용 종료) 저장된 지금 센터를 돌려줘 화면이 그 센터로 옮겨 가게 한다
     */
    private function getViewingCenterId(): ?int
    {
        $requestedCenterId = $this->getRequestedCenterId();

        if ($requestedCenterId === null) {
            return $this->center_id;
        }

        // 한 응답에 내 계정 행이 여러 번 들어가도(메시지 보낸 사람 등) 한 번만 확인한다
        $cacheKey = 'responded_center:' . static::class . ':' . $this->id . ':' . $requestedCenterId;

        if (!request()->attributes->has($cacheKey)) {
            request()->attributes->set($cacheKey, $this->getCurrentCenter() !== null);
        }

        return request()->attributes->get($cacheKey) ? $requestedCenterId : $this->center_id;
    }

    // 계정 응답의 지금 센터 (getRespondedCenterId 의 센터). 불러 둔 관계가 같은 센터면 그대로 쓴다
    public function getRespondedCenter(): ?Center
    {
        $centerId = $this->getRespondedCenterId();

        if ($this->relationLoaded('center') && $this->center?->id === $centerId) {
            return $this->center;
        }

        return $centerId === null ? null : Center::withTrashed()->find($centerId);
    }
}
