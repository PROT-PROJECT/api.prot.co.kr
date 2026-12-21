<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\NoticeRequest as UserNoticeRequest;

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
