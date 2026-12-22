<?php

namespace App\Utils;

final class Constants
{
    const FORBIDDEN_MESSAGE = "권한이 없습니다.";
    const UNAUTHORIZED_MESSAGE = "로그인이 필요합니다.";

    // 센터 가입 코드, 트레이너 코드에 쓰는 글자. 헷갈리는 0, O, 1, I 를 뺀 영문 대문자와 숫자
    const CODE_CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    const CODE_LENGTH = 5;

    // 회원, 트레이너 토큰을 재발급한 뒤 예전 토큰을 더 받는 시간(초). 재발급하는 동안 같이 나간 요청이 401 이 되지 않게 한다 (정해야할것 01-M, RespondsWithToken)
    const RENEWED_TOKEN_GRACE_SECONDS = 60;

    const CLIENT_PLATFORM_HEADER = 'X-Client-Platform';
}
