<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

// 트레이너 자격증. 트레이너가 프로필 저장으로 만들고 고치며, 인증(verified_at)은 관리자만 채운다 (정해야할것 06-8)
class TrainerCertificate extends BaseModel
{
    use HasFactory;

    // 인증을 풀게 하는 내용 (트레이너가 이 중 하나를 바꾸면 인증 전으로 돌아간다)
    const VERIFIED_FIELDS = ['name', 'issuer', 'acquired_year'];

    // 트레이너 프로필 저장이 보낸 자격증 id 가 내 자격증이 아닐 때. 프로필 편집을 연 사이 관리자가 지운 자격증이면 다시 열어야 지운 자격증이 빠진 목록으로 저장할 수 있다
    const NOT_FOUND_MESSAGE = '자격증을 찾을 수 없습니다. 프로필 편집을 다시 열어주세요.';

    // 자격증 이름, 발행처 최대 길이. 자격증 시트에 최대 길이가 없어 정했다
    const NAME_MAX_LENGTH = 50;
    const ISSUER_MAX_LENGTH = 50;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public function trainerProfile()
    {
        return $this->belongsTo(TrainerProfile::class);
    }
}
