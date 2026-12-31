<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // 공공데이터포털 서비스 키. 국세청 사업자등록 상태조회(센터 가입의 사업자 확인, BusinessNumberChecker)와 한국천문연구원 특일 정보(공휴일, HolidaySync)가 같이 쓴다
    'nts' => [
        'service_key' => env('NTS_SERVICE_KEY'),
    ],

    // FCM 기기 푸시 (App\Services\Fcm). Firebase 서비스 계정 키 파일 경로 (저장소 루트 기준)
    'fcm' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    // 토스페이먼츠 결제 승인, 취소 (App\Services\TossPayments). 회원앱 PT 예약 신청 때 결제한다 (정해야할것 00-5)
    // 운영서버는 센터마다 대표가 등록한 키로 결제받는다 (CenterTossKey, 사용자 결정 12-11). 이 키(토스 문서 테스트 키)는 센터 키가 없는 결제 주문(center_toss_key_id 가 null)에 쓴다
    // 로컬과 개발서버의 결제와 운영서버에서 센터 키 기능 전에 만든 주문이다 (사용자 지시 12-11). 프론트 NEXT_PUBLIC_TOSS_CLIENT_KEY 와 같은 상점의 키여야 한다
    'toss' => [
        'secret_key' => env('TOSS_SECRET_KEY'),
        // 가짜 서버로 시험할 때만 바꾼다. 결제와 자동결제가 같이 쓴다
        'base_url' => env('TOSS_BASE_URL', 'https://api.tosspayments.com/v1'),
    ],

    // 센터가 프로티에 내는 월 이용요금의 자동결제(빌링) 시크릿 키 (App\Services\TossBilling, 고객 답 12-14). 프로티 명의 토스페이먼츠 계정의 API 개별 연동 키다
    // 프론트 NEXT_PUBLIC_TOSS_BILLING_CLIENT_KEY 와 같은 상점의 키여야 한다. 위 PT 결제 키, 센터마다 등록하는 키(CenterTossKey)와 섞지 않는다. 없으면 이용요금을 결제하지 않고 새 센터는 결제 없이 이용한다
    'toss_billing' => [
        'secret_key' => env('TOSS_BILLING_SECRET_KEY'),
    ],

    // 문자 발송 업체. sens(기본) 또는 solapi
    'sms_provider' => env('SMS_PROVIDER', 'sens'),

    'solapi' => [
        'api_key' => env('SOLAPI_API_KEY'),
        'api_secret' => env('SOLAPI_API_SECRET'),
        'from' => env('SOLAPI_FROM'),
    ],

    // 네이버 클라우드 SENS 문자 발송 (App\Services\Sms). 휴대폰 인증번호와 대표 웹 일괄 연동 요청 문자를 보낸다 (정해야할것 00-11)
    // 인증키는 SENS 권한만 준 Sub Account(prot-sens-api)의 Access Key, 서비스 아이디는 SENS 프로젝트의 SMS 서비스 아이디, 발신번호는 SENS 에 등록한 번호(하이픈 없이)다
    'sens' => [
        'access_key' => env('NCP_ACCESS_KEY'),
        'secret_key' => env('NCP_SECRET_KEY'),
        'service_id' => env('NCP_SENS_SERVICE_ID'),
        'from' => env('NCP_SENS_FROM'),
        // 운영이 아닌 곳(개발서버)에서도 실제 문자를 받는 번호 (쉼표로 여러 개). 팀원 번호만 적는다. 운영은 이 값과 상관없이 모든 번호에 보낸다
        'test_contacts' => collect(explode(',', (string) env('SMS_TEST_CONTACTS', '')))
            ->map(fn ($contact) => preg_replace('/\D/', '', $contact))
            ->filter()
            ->values()
            ->all(),
    ],

];
