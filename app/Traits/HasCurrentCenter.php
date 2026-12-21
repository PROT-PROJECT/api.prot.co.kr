<?php

namespace App\Traits;

use App\Models\Center;
use App\Models\Owner;

trait HasCurrentCenter
{
    abstract public function canUseCenter(Center $center): bool;

    private array $checkedCenterUses = [];

    public function canUseCenterId(int $centerId): bool
    {
        if (!array_key_exists($centerId, $this->checkedCenterUses)) {
            $center = Center::query()->find($centerId);
            $this->checkedCenterUses[$centerId] = $center !== null && $this->canUseCenter($center);
        }

        return $this->checkedCenterUses[$centerId];
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function getRequestedCenterId(): ?int
    {
        $headerValue = request()->header(Center::REQUEST_HEADER);

        if ($headerValue === null || $headerValue === '' || request()->attributes->get('ignores_requested_center') || !$this->is(auth()->user())) {
            return null;
        }

        $centerId = filter_var($headerValue, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $centerId === false ? 0 : $centerId;
    }

    public function getCurrentCenterId(): ?int
    {
        return $this->getRequestedCenterId() ?? $this->center_id;
    }

    public function getCurrentCenter(): ?Center
    {
        $centerId = $this->getCurrentCenterId();

        if ($centerId === null) {
            return null;
        }

        $center = Center::query()->find($centerId);

        return $center && $this->canUseCenter($center) ? $center : null;
    }

    public function ignoreRequestedCenter(): static
    {
        request()->attributes->set('ignores_requested_center', true);

        return $this;
    }

    public function getRespondedCenterId(): ?int
    {
        return $this->getUnavailableCenter() === null ? $this->getViewingCenterId() : null;
    }

    public function getUnavailableCenter(): ?Center
    {
        $centerId = $this instanceof Owner || !$this->is(auth()->user()) ? null : $this->getViewingCenterId();

        if ($centerId === null) {
            return null;
        }

        $cacheKey = "unavailable_center:{$centerId}";

        if (!request()->attributes->has($cacheKey)) {
            $center = Center::query()->find($centerId);
            request()->attributes->set($cacheKey, $center?->isUsable() === false ? $center : null);
        }

        return request()->attributes->get($cacheKey);
    }

    private function getViewingCenterId(): ?int
    {
        $requestedCenterId = $this->getRequestedCenterId();

        if ($requestedCenterId === null) {
            return $this->center_id;
        }

        $cacheKey = 'responded_center:' . static::class . ':' . $this->id . ':' . $requestedCenterId;

        if (!request()->attributes->has($cacheKey)) {
            request()->attributes->set($cacheKey, $this->getCurrentCenter() !== null);
        }

        return request()->attributes->get($cacheKey) ? $requestedCenterId : $this->center_id;
    }

    public function getRespondedCenter(): ?Center
    {
        $centerId = $this->getRespondedCenterId();

        if ($this->relationLoaded('center') && $this->center?->id === $centerId) {
            return $this->center;
        }

        return $centerId === null ? null : Center::withTrashed()->find($centerId);
    }
}
