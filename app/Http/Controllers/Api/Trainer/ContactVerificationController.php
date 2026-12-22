<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ContactVerificationController as UserContactVerificationController;
use App\Models\Trainer;

/*
 * 트레이너앱의 휴대폰 인증 (트레이너 가입, 로그인). 발송, 확인 순서와 횟수 제한은 회원앱과 같고 인증은 트레이너 표 것으로 따로 둔다.
 * 같은 번호로 회원 계정도 가진 사람이 회원앱에서 받은 인증으로 트레이너앱에 로그인하거나, 한 앱의 발송이 다른 앱의 인증번호를 바꾸지 않게 한다
 */
class ContactVerificationController extends UserContactVerificationController
{
    protected const ACCOUNT_CLASS = Trainer::class;
}
