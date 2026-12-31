<?php

namespace App\Traits;

use App\Enums\ClientPlatform;
use App\Enums\ConsentDocument;
use App\Models\CheckIn;
use App\Models\ConsentRecord;
use App\Models\LocationUsage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait RecordsConsents
{
    public function consentRecords()
    {
        return $this->morphMany(ConsentRecord::class, 'account');
    }

    public function recordConsent(string $document, ?int $centerId = null): void
    {
        $this->consentRecords()->create([
            'document' => $document,
            'version' => ConsentRecord::versionOf($document),
            'center_id' => $centerId,
            'platform' => ClientPlatform::fromRequest(request()),
            'agreed_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }

    public function agreeLocationTerms(): void
    {
        DB::transaction(function () {
            $account = static::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($account->location_agreed_at === null) {
                $account->update(['location_agreed_at' => now()->format('Y-m-d H:i:s')]);
                $account->recordConsent(ConsentDocument::LOCATION_TERMS);
            }
        });
    }

    /*
     * 위치 동의 철회. 약관에 적은 대로 위치 이용 사실 확인자료와 비콘 측위 값(minor, 신호 세기)을 지운다.
     * 출석 결과(입장, 퇴장 시각)는 헬스장이 이용계약 근거로 보관하는 기록이라 남긴다
     */
    public function withdrawLocationTerms(): void
    {
        DB::transaction(function () {
            $account = static::query()->lockForUpdate()->findOrFail($this->getKey());

            $account->update(['location_agreed_at' => null]);
            $account->withdrawConsent(ConsentDocument::LOCATION_TERMS);
            LocationUsage::query()->whereMorphedTo('account', $account)->delete();

            if ($account instanceof User) {
                CheckIn::query()
                    ->whereIn('center_user_id', $account->centerUsers()->getRelated()->newQuery()->withTrashed()
                        ->where(fn ($query) => $query->where('user_id', $account->id)->orWhere('withdrawn_user_id', $account->id))
                        ->select('id'))
                    ->where(fn ($query) => $query->whereNotNull('beacon_minor')->orWhereNotNull('beacon_rssi'))
                    ->update(['beacon_minor' => null, 'beacon_rssi' => null]);
            }
        });
    }

    // 지점을 주지 않으면 지점 없는 동의(프로티 자체)만 철회한다
    public function withdrawConsent(string $document, ?int $centerId = null): void
    {
        $this->consentRecords()
            ->where('document', $document)
            ->where('center_id', $centerId)
            ->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => now()->format('Y-m-d H:i:s')]);
    }
}
