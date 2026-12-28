<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Models\Center;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 지점별 광고 수신 (회원, 트레이너). 프로티 자체 광고(알림 설정의 프로모션)와 따로 받는다. 동의 상태는 지점을 적은 MARKETING 동의 기록이다
class MarketingCenterController extends ApiController
{
    public function index()
    {
        return $this->success($this->list(auth()->user()));
    }

    public function update(Request $request, Center $center)
    {
        $request->validate(['is_enabled' => ['required', 'boolean']]);
        $isEnabled = $request->boolean('is_enabled');

        $isLinked = DB::transaction(function () use ($center, $isEnabled) {
            $account = auth()->user()::query()->lockForUpdate()->findOrFail(auth()->id());

            if (!$this->centerIds($account)->contains($center->id)) {
                return false;
            }

            $isAgreed = $account->consentRecords()->where('document', ConsentDocument::MARKETING)->where('center_id', $center->id)->whereNull('withdrawn_at')->exists();
            if ($isEnabled && !$isAgreed) {
                $account->recordConsent(ConsentDocument::MARKETING, $center->id);
            }
            if (!$isEnabled) {
                $account->withdrawConsent(ConsentDocument::MARKETING, $center->id);
            }

            return true;
        });

        if (!$isLinked) {
            return $this->failed('연결된 헬스장이 아닙니다.');
        }

        return $this->success($this->list(auth()->user()));
    }

    // 회원은 연결한 지점, 트레이너는 근무 중인 소속 지점
    private function centerIds($account)
    {
        return $account instanceof User ? $account->centerUsers()->pluck('center_id') : $account->centerTrainers()->where('status', \App\Enums\CenterTrainerStatus::ACTIVE)->pluck('center_id');
    }

    private function list($account)
    {
        $agreedIds = $account->consentRecords()->where('document', ConsentDocument::MARKETING)->whereNotNull('center_id')->whereNull('withdrawn_at')->pluck('center_id');

        return Center::query()->whereKey($this->centerIds($account))->orderBy('name')->get()->map(fn (Center $center) => [
            'center_id' => $center->id,
            'center_name' => $center->name,
            'center_contact' => $center->contact,
            'is_enabled' => $agreedIds->contains($center->id) ? 1 : 0,
        ]);
    }
}
