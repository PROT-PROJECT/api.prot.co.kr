<?php

namespace App\Models;

use App\Enums\ConsentDocument;

class ConsentRecord extends BaseModel
{
    // 동의한 본문의 버전. 본문이 바뀐 문서만 올린다 (versionOf)
    const CURRENT_VERSION = '2027-01-06';

    // 지점 개인정보 제공 동의 글은 바뀌지 않았다
    const CENTER_SHARING_VERSION = '2027-01-01';

    public static function versionOf(string $document): string
    {
        return $document === ConsentDocument::CENTER_THIRD_PARTY ? self::CENTER_SHARING_VERSION : self::CURRENT_VERSION;
    }

    protected $guarded = ['id'];

    public function account()
    {
        return $this->morphTo();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
