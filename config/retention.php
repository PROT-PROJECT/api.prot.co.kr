<?php

return [
    // 탈퇴한 회원의 출석 기록을 분리해 보관하는 일수 (보관을 시작한 날부터). 기간은 이 값 하나만 바꾼다 (CheckInRetention::days 가 검사한다)
    'check_in_days' => env('CHECK_IN_RETENTION_DAYS', 365),
];
