<?php

namespace App\Traits;

use Illuminate\Support\Carbon;

trait RevokesTokensOnPasswordChange
{
    /*
     * 비밀번호를 바꾸기 전에 발급한 토큰인지 ($issuedAt 은 토큰의 발급 시각 iat, 초). 바꾼 적이 없으면 false 다 (정해야할것 01-M)
     * 바꾼 시각은 초까지 저장해서, 바꾼 그 초에 발급한 토큰은 막지 않는다 (비밀번호를 바꾸고 바로 로그인한 토큰이 막히지 않게)
     */
    public function isTokenIssuedBeforePasswordChange(int $issuedAt): bool
    {
        return $this->password_changed_at !== null && $issuedAt < Carbon::parse($this->password_changed_at)->timestamp;
    }
}
