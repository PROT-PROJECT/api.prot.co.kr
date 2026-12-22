<?php

namespace App\Exceptions;

use RuntimeException;

// 네이버 클라우드 SENS 문자 발송이 실패했다. 메시지는 화면에 보여줄 문구이고, SENS 응답은 로그에 남긴다 (App\Services\Sms)
// 컨트롤러가 받아 403 으로 돌려준다
class SmsException extends RuntimeException
{
}
