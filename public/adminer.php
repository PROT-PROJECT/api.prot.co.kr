<?php

const ADMINER_ALLOWED_IPS = ['5.154.253.101'];

if (!in_array($_SERVER['REMOTE_ADDR'], ADMINER_ALLOWED_IPS, true)) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../resources/adminer/adminer.php';
