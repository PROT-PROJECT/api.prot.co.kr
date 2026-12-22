<?php

namespace App\Models;

use App\Enums\MessageType;
use App\Traits\UseMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

// 대화의 메시지 한 개 (12). 보내기는 Conversation::sendMessage 로 한다
class Message extends BaseModel implements HasMedia
{
    use HasFactory, UseMedia;

    // 글 최대 길이 (입력칸에 최대 길이가 없어 정했다)
    const BODY_MAX_LENGTH = 1000;

    /*
     * 첨부 파일로 받지 않는 형식. 첨부는 원본 주소를 그대로 내려주므로 브라우저가 열면 스크립트가 도는 형식(웹 문서, SVG, 스크립트)을 막는다.
     * Spatie 가 저장을 막는 형식(php, pl, cgi 등)은 검증 규칙이 같이 막는다 (BaseFormRequest::blockedExtensionRule). 받는 형식을 정한 화면이 없어 나머지 파일은 받는다
     */
    const BLOCKED_ATTACHMENT_EXTENSIONS = ['html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'xml', 'js', 'mjs'];

    protected $guarded = ['id'];

    protected $casts = [
    ];

    protected $collection = 'photo_img';

    public function registerMediaCollections(): void
    {
        $this->addOptimizedMediaCollection('photo_img')->singleFile();
        // 내려받는 파일이라 경량본 없이 원본을 둔다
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

    // 메시지 푸시 내용과 대화 목록의 마지막 메시지. 글이 아니면 종류 문구 ("사진", "파일", "PT 수업이 끝났어요")
    public function getPreview(): string
    {
        return $this->type === MessageType::TEXT ? $this->body : MessageType::getLabel($this->type);
    }

    /*
     * 그 계정이 보내지 않은 메시지 (읽음, 읽지 않은 수). 회원, 트레이너, 대표는 id 가 겹쳐 보낸 사람의 종류와 id 를 같이 본다.
     * whereNotMorphedTo 는 MySQL 의 <=> 를 써 테스트 DB(SQLite)에서 돌지 않아 직접 쓴다 (sender 칸은 비지 않는다)
     */
    public function scopeWhereNotSentBy(Builder $query, Model $account): void
    {
        $query->whereNot(fn (Builder $senderQuery) => $senderQuery
            ->where($senderQuery->qualifyColumn('sender_type'), $account->getMorphClass())
            ->where($senderQuery->qualifyColumn('sender_id'), $account->getKey()));
    }

    // 그 계정이 받고 아직 읽지 않은 메시지 (12 읽음, 대화 목록 unread_count, 03 트레이너 홈 문의 카드). 그 계정이 보낸 메시지는 읽지 않은 것으로 보지 않는다
    public function scopeUnreadBy(Builder $query, Model $account): void
    {
        $query->whereNotSentBy($account)->whereNull($query->qualifyColumn('read_at'));
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    // 보낸 사람 (회원 User, 트레이너 Trainer, 대표 Owner). 탈퇴한 사람도 이름이 보인다
    public function sender()
    {
        return $this->morphTo()->withTrashed();
    }

    // 안내 카드가 가리키는 수업 (LESSON_ENDED, JOURNAL_ARRIVED)
    public function lesson()
    {
        return $this->belongsTo(Lesson::class);
    }
}
