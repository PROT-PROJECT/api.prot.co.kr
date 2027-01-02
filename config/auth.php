<?php

return [
    'defaults' => [
        'guard' => 'api',
        'passwords' => 'users',
    ],

    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],

        'api' => [
            'driver' => 'jwt',
            'provider' => 'users',
            'hash' => false,
        ],

        // 관리자 로그인. 회원과 같은 비밀키로 토큰을 만들지만 토큰에 모델이 적혀 있어(config/jwt.php 의 lock_subject)
        // 회원 토큰은 이 가드에서, 관리자 토큰은 api 가드에서 통하지 않는다
        'admin' => [
            'driver' => 'jwt',
            'provider' => 'admins',
            'hash' => false,
        ],

        // 트레이너앱 로그인. 관리자와 같이 토큰에 모델이 적혀 있어(lock_subject) 회원 토큰과 서로 통하지 않는다
        'trainer' => [
            'driver' => 'jwt',
            'provider' => 'trainers',
            'hash' => false,
        ],

        // 대표 웹 로그인. 관리자와 같이 토큰에 모델이 적혀 있어(lock_subject) 회원, 트레이너, 관리자 토큰과 서로 통하지 않는다
        'owner' => [
            'driver' => 'jwt',
            'provider' => 'owners',
            'hash' => false,
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => App\Models\User::class,
        ],

        'admins' => [
            'driver' => 'eloquent',
            'model' => App\Models\Admin::class,
        ],

        'trainers' => [
            'driver' => 'eloquent',
            'model' => App\Models\Trainer::class,
        ],

        'owners' => [
            'driver' => 'eloquent',
            'model' => App\Models\Owner::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => 'password_resets',
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => 10800,

];
