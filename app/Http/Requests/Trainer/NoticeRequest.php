<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\NoticeRequest as UserNoticeRequest;

// 트레이너 헬스장 소식 목록. 회원 소식 목록과 같은 조건이다 (회원, 관리자는 NoticeRequest, 대표는 Owner\NoticeRequest 를 쓴다)
class NoticeRequest extends BaseFormRequest
{
    public function index()
    {
        return UserNoticeRequest::appIndexRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
