<?php

// DB 관리 도구(Adminer)는 아래 IP 에서만 열린다. 그 밖의 접속에는 파일이 없는 것처럼 404 로 응답한다
// 실제 Adminer 파일은 주소로 직접 열 수 없게 public 밖(resources/adminer)에 둔다
// 서버 앞에 로드밸런서 같은 중계 서버가 있으면 REMOTE_ADDR 이 중계 서버 주소가 되어 아무도 열 수 없으니 그 서버에 맞게 고친다
const ADMINER_ALLOWED_IPS = ['5.154.253.101'];

if (!in_array($_SERVER['REMOTE_ADDR'], ADMINER_ALLOWED_IPS, true)) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../resources/adminer/adminer.php';
