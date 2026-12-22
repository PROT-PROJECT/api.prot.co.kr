<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\TossKeyRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterTossKey;
use Illuminate\Support\Facades\DB;

/*
 * 대표 지금 센터의 토스페이먼츠 키 (설정 토스페이먼츠 결제 카드, 사용자 결정 12-11, 정해야할것 00-5).
 * 센터는 프로티 가입 주소로 토스페이먼츠에 하위 가맹점으로 가입하고, 받은 주문서형, 결제창형 연동 라이브 키를 등록한다.
 * 운영서버는 키를 등록한 센터만 회원앱에서 결제를 받는다. 로컬과 개발서버는 이 키를 쓰지 않고 모든 센터가 .env 의 토스 테스트 키로 결제한다 (Center::receivesAppPayment).
 * 등록과 해제 모두 지금 센터 정보(토스페이먼츠 키를 실은 CenterResource)를 돌려준다. 시크릿 키는 돌려주지 않는다
 */
class TossKeyController extends ApiController
{
    /** 키 등록, 변경. 같은 클라이언트 키면 시크릿 키만 바꾸고(시크릿 키 재발급), 다른 클라이언트 키면 쓰던 키를 해제하고 새로 등록한다 (CenterTossKey::register)
     */
    public function update(TossKeyRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        DB::transaction(function () use ($center, $request) {
            // 같은 센터 등록이 동시에 들어와도 쓰는 키가 하나만 남게 센터 행을 잡아 줄을 세운다
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            CenterTossKey::register($center, $request->client_key, $request->secret_key);
        });

        return $this->success(CenterResource::make($center->load('tossKey')));
    }

    /** 키 등록 해제. 운영서버에서는 이 센터가 회원앱에서 결제를 받지 않고 결제 상품도 결제 없이 신청한다. 해제한 키로 받은 결제는 그 키로 환불한다
     */
    public function destroy()
    {
        $center = $this->getCurrentCenterOrFail();

        DB::transaction(function () use ($center) {
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            CenterTossKey::unregister($center);

            if (!$center->load('tossKey')->receivesAppPayment()) {
                $center->update(['is_point_enabled' => 0]);
            }
        });

        return $this->success(CenterResource::make($center->load('tossKey')));
    }
}
