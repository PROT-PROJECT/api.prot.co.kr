<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ContactVerificationController as UserContactVerificationController;
use App\Models\Owner;

/*
 * 대표 웹의 휴대폰 인증 (센터 가입, 비밀번호 찾기). 발송, 확인 순서와 횟수 제한은 회원앱과 같고 인증은 대표 표 것으로 따로 둔다.
 * 같은 번호로 회원 계정도 가진 사람이 회원앱에서 받은 인증으로 대표 비밀번호를 바꾸거나, 한 앱의 발송이 다른 앱의 인증번호를 바꾸지 않게 한다
 */
class ContactVerificationController extends UserContactVerificationController
{
    protected const ACCOUNT_CLASS = Owner::class;
}
