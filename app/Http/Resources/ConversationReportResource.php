<?php

namespace App\Http\Resources;

use App\Models\ConversationReport;
use App\Models\User;
use App\Traits\MasksMemberInfo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationReportResource extends JsonResource
{
    use MasksMemberInfo;

    public function toArray(Request $request): array
    {
        $reporter = $this->resource->getReporter();

        return [
            'id' => $this->id,
            'reason' => $this->reason,
            'reporter_type' => $reporter->getMorphClass(),
            'reporter_name' => $reporter instanceof User ? self::toMemberName($reporter->name, $request) : $reporter->name,
            'handled_at' => $this->handled_at,
            'created_at' => $this->created_at,
        ];
    }
}
