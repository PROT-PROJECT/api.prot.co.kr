<?php

namespace App\Http\Resources;

use App\Models\ConsentRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConsentRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document' => $this->document,
            'version' => $this->version,
            'center' => $this->center ? ['id' => $this->center->id, 'name' => $this->center->name] : null,
            'platform' => $this->platform,
            'agreed_at' => $this->agreed_at,
            'withdrawn_at' => $this->withdrawn_at,
        ];
    }
}
