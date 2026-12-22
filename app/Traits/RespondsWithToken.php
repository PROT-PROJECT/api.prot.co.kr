<?php

namespace App\Traits;

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\AuthUtils;
use App\Utils\Constants;

// 회원, 트레이너, 대표의 가입, 로그인, 계정 복구 응답 (ApiController 를 상속한 컨트롤러가 쓴다)
trait RespondsWithToken
{
    /*
     * 유효 시간(분)을 정해 계정 종류의 가드(회원 api, 트레이너 trainer, 대표 owner)로 토큰을 만든다 (정해야할것 01-D).
     * 응답은 회원 {token, user}, 트레이너 {token, trainer}, 대표 {token, owner} 다 (계정 종류마다의 가드와 키는 AuthUtils).
     * 토큰을 만들면서 이 요청의 로그인한 사람으로 둔다. 그래야 응답의 계정이 본인 응답(연락처, 트레이너 코드, 대표의 센터 코드)이 된다
     */
    protected function respondWithToken(User|Trainer|Owner $account, int $ttlMinutes, array $data = [])
    {
        $guard = AuthUtils::getGuard($account);
        $token = auth($guard)->setTTL($ttlMinutes)->login($account);
        auth()->shouldUse($guard);
        // 새로 들어오는 것이라 화면이 보낸 예전 센터 대신 저장된 지금 센터를 돌려준다 (대표는 들어온 지점, 00 공통 규칙 지금 센터)
        $account->ignoreRequestedCenter();

        return $this->success([
            ...$data,
            'token' => $token,
            AuthUtils::getResponseKey($account) => AuthUtils::makeResource($account->load('center')),
        ]);
    }

    /*
     * 로그인한 계정에 새 토큰(30일)을 준다. 회원앱, 트레이너앱이 앱을 열 때 부른다 (정해야할것 01-D, 프론트 AppTokenRenewal).
     * 쓰는 사람은 로그인이 끊기지 않고, 30일 동안 쓰지 않은 사람만 다시 로그인한다. 만료된 토큰은 가드 미들웨어가 401 로 막아 재발급하지 않는다.
     * 예전 토큰은 무효화한다. 복사된 토큰은 본인이 다음에 재발급하면 끊긴다 (정해야할것 01-M).
     *   재발급하는 동안 같이 나간 요청이 401 이 되지 않게 60초 동안은 더 받는다 (Constants::RENEWED_TOKEN_GRACE_SECONDS).
     *   이 유예는 재발급에만 둔다. 로그아웃, 탈퇴는 config 의 blacklist_grace_period(0)대로 바로 끊는다.
     *   다만 재발급하고 60초 안에 예전 토큰으로 로그아웃하면 그 토큰은 이미 무효화 목록에 있어 60초가 지날 때 끊긴다 (tymon Blacklist::add 가 다시 넣지 않는다).
     *   재발급 응답을 받지 못하면(통신 끊김) 60초 뒤 예전 토큰도 끊겨 다시 로그인해야 한다
     * tymon 의 refresh() 는 쓰지 않는다. 새 토큰이 처음 로그인의 iat 를 이어받아 refresh_ttl 을 처음 로그인부터 세서, 그 기간이 지나면 연장되지 않는다.
     * 응답은 {token} 이다. 계정 정보는 주지 않는다 (로그인 응답과 달리 화면이 보고 있는 지금 센터를 바꾸지 않는다)
     */
    protected function respondWithRenewedToken()
    {
        $account = auth()->user();
        $blacklist = auth()->blacklist();
        $gracePeriod = $blacklist->getGracePeriod();

        try {
            $blacklist->setGracePeriod(Constants::RENEWED_TOKEN_GRACE_SECONDS);
            auth()->invalidate();
        } finally {
            $blacklist->setGracePeriod($gracePeriod);
        }

        return $this->success([
            'token' => auth()->setTTL((int) config('jwt.ttl'))->login($account),
        ]);
    }
}
