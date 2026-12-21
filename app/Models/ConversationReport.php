<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ConversationReport extends BaseModel
{
    use HasFactory;

    const ALREADY_REPORTED_MESSAGE = '이미 신고한 대화입니다.';

    const NOTHING_TO_HANDLE_MESSAGE = '처리할 신고가 없습니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function scopePending(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('handled_at'));
    }

    public function getReporter(): User|Trainer
    {
        return $this->user ?? $this->trainer;
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
