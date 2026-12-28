<?php

namespace App\Models;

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
