<?php

namespace App\Models;

use App\Enums\MessageType;
use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

class Message extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    const BODY_MAX_LENGTH = 1000;

    const BLOCKED_ATTACHMENT_EXTENSIONS = ['html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'js', 'mjs'];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    protected $collection = 'photo_img';

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('photo_img')->singleFile();
        $this->addMediaCollection('attachment_file')->singleFile();
    }

    public function photoImg()
    {
        $this->collection = 'photo_img';
        return $this;
    }

    public function attachmentFile()
    {
        $this->collection = 'attachment_file';
        return $this;
    }

    public function getPreview(): string
    {
        return $this->type === MessageType::TEXT ? $this->body : MessageType::getLabel($this->type);
    }

    public function scopeWhereNotSentBy(Builder $query, Model $account): void
    {
        $query->whereNot(fn (Builder $senderQuery) => $senderQuery
            ->where($senderQuery->qualifyColumn('sender_type'), $account->getMorphClass())
            ->where($senderQuery->qualifyColumn('sender_id'), $account->getKey()));
    }

    public function scopeUnreadBy(Builder $query, Model $account): void
    {
        $query->whereNotSentBy($account)->whereNull($query->qualifyColumn('read_at'));
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender()
    {
        return $this->morphTo()->withTrashed();
    }

    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }
}
