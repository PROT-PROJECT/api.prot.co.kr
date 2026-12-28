<?php

namespace App\Models;

use App\Enums\ConsentDocument;
use Illuminate\Support\Facades\DB;

class PtHealthRecord extends BaseModel
{
    const FIELDS = ['pain_parts', 'avoid_moves', 'intensity_notes'];

    protected $guarded = ['id'];

    protected $casts = [
        'pain_parts' => 'encrypted',
        'avoid_moves' => 'encrypted',
        'intensity_notes' => 'encrypted',
    ];

    public function ptTicket()
    {
        return $this->belongsTo(PtTicket::class);
    }

    // 지우고, 같은 지점의 다른 이용권에 남은 기록이 없으면 동의 내역도 철회로 남긴다
    public function deleteAndWithdraw(): void
    {
        $this->delete();

        if (!static::query()->where('user_id', $this->user_id)->where('center_id', $this->center_id)->exists()) {
            User::withTrashed()->find($this->user_id)?->withdrawConsent(ConsentDocument::PT_HEALTH, $this->center_id);
        }
    }

    // 값은 남기지 않고 누가 언제 무엇을 했는지만 남긴다
    public static function logAccess(int $ptTicketId, string $action): void
    {
        DB::table('pt_health_access_logs')->insert([
            'pt_ticket_id' => $ptTicketId,
            'account_type' => auth()->user()->getMorphClass(),
            'account_id' => auth()->id(),
            'action' => $action,
            'created_at' => now()->format('Y-m-d H:i:s'),
        ]);
    }
}
