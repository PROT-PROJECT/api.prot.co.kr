<?php

namespace App\Traits;

use Illuminate\Support\Facades\Hash;

// 비밀번호로 로그인하는 계정 (대표 Owner, 관리자 Admin). 해시하지 않은 값을 넣으면 해시해서 저장한다
trait HashesPassword
{
    public function setPasswordAttribute($password)
    {
        $this->attributes['password'] = Hash::needsRehash($password) ? Hash::make($password) : $password;
    }
}
