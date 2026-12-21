<?php

namespace App\Utils;

final class Constants
{
    const FORBIDDEN_MESSAGE = "권한이 없습니다.";
    const UNAUTHORIZED_MESSAGE = "로그인이 필요합니다.";

    const CODE_CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    const CODE_LENGTH = 5;

    const RENEWED_TOKEN_GRACE_SECONDS = 60;

    const CLIENT_PLATFORM_HEADER = 'X-Client-Platform';
}
