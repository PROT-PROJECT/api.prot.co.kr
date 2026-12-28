<?php

namespace App\Traits;

use App\Enums\ClientPlatform;
use App\Enums\ConsentDocument;
use App\Models\ConsentRecord;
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

    public function withdrawConsent(string $document): void
    {
        $this->consentRecords()
            ->where('document', $document)
            ->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => now()->format('Y-m-d H:i:s')]);
    }
}
