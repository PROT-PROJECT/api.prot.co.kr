<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;
use Illuminate\Support\Str;

/*
 * 앱, 대표 웹, 관리자 웹은 글을 multipart 로 보내서 브라우저가 줄바꿈(LF)을 CRLF 로 바꿔 보낸다 (HTML 표준의 multipart 인코딩).
 * 그대로 두면 줄바꿈 하나가 두 글자로 세어져, 줄바꿈을 한 글자로 세는 화면의 글자 수보다 먼저 max 에 걸린다.
 * 그래서 모든 요청 글의 CRLF 를 LF 로 되돌린 뒤 검사하고 저장한다
 */
class NormalizeLineEndings extends TransformsRequest
{
    // 비밀번호는 받은 그대로 둔다 (TrimStrings 와 같다)
    protected $except = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    protected function transform($key, $value)
    {
        if (in_array($key, $this->except, true) || ! is_string($value)) {
            return $value;
        }

        return Str::replace("\r\n", "\n", $value);
    }
}
