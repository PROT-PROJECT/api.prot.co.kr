<?php

namespace App\Http\Resources;

use App\Models\Center;
use App\Services\CenterAppStats;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterAppStatResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'linked_member_count' => (int) $this->linked_member_count,
            'app_member_count' => CenterAppStats::limitMemberCount((int) $this->app_member_count),
            'web_member_count' => CenterAppStats::limitMemberCount((int) $this->web_member_count),
            'check_in_count' => (int) $this->check_in_count,
            'pt_booking_count' => (int) $this->pt_booking_count,
            'install_click_count' => (int) $this->install_click_count,
            'ios_install_click_count' => (int) $this->ios_install_click_count,
            'android_install_click_count' => (int) $this->android_install_click_count,
            'other_install_click_count' => (int) $this->other_install_click_count,
        ];
    }
}
