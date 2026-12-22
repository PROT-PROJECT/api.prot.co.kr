<?php

namespace App\Http\Requests\Trainer;

use App\Enums\UserStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\TrainerUser;
use Illuminate\Validation\Rule;

// 트레이너 회원 목록, 회원 상세의 코칭 메모. 회원의 트레이너 코드 등록은 TrainerUserRequest 를 쓴다
class TrainerUserRequest extends BaseFormRequest
{
    // 이름 검색과 상태 칩. 정렬(최근활동순)은 고르는 목록이 없어 받지 않는다
    public function index()
    {
        return self::listRules();
    }

    // 코칭 메모 수정하기. 비워서 보내면 메모를 지운다 (정해야할것 11-G). 줄바꿈 CRLF 는 NormalizeLineEndings 미들웨어가 LF 로 되돌린다
    public function updateCoachingMemo()
    {
        return [
            'coaching_memo' => ['nullable', 'string', 'max:' . TrainerUser::COACHING_MEMO_MAX_LENGTH],
        ];
    }

    // 트레이너 기준 상태로 거른다 (휴면 없이 신규가 있다). 대표 웹 트레이너의 회원 리스트도 같은 규칙이다
    public static function listRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(UserStatus::getTrainerValues())],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
