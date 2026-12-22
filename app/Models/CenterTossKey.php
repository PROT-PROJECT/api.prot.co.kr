<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

/*
 * 센터의 토스페이먼츠 연동 키 (사용자 결정 12-11, 정해야할것 00-5).
 * 센터는 프로티 가입 주소로 토스페이먼츠에 하위 가맹점으로 가입하고, 결제 대금은 센터가 가입할 때 넣은 계좌로 정산된다.
 * 대표는 대표 웹 설정에서 그 상점의 주문서형, 결제창형 연동 라이브 키(클라이언트 키 live_gck_, 시크릿 키 live_gsk_)를 등록한다.
 * 운영서버는 키를 등록한 센터만 회원앱에서 결제를 받는다 (Center::receivesAppPayment). 로컬과 개발서버는 이 키를 쓰지 않고 모든 센터가 .env 의 토스 테스트 키로 결제한다 (사용자 지시 12-11).
 * 센터마다 지우지 않은 행 하나를 쓴다. 결제 주문(PtBookingOrder)이 결제한 키 행을 가리켜서, 키를 바꾸거나 등록을 해제해도 전에 받은 결제는 그 행의 키로 조회하고 환불한다.
 *   같은 클라이언트 키를 다시 등록하면 그 행의 시크릿 키만 바꾼다. 토스는 시크릿 키를 재발급하면 7일 뒤 예전 시크릿 키를 만료하므로, 같은 상점의 예전 결제도 새 시크릿 키로 환불하게 한다
 *   다른 클라이언트 키(다른 상점)로 바꾸거나 등록을 해제하면 쓰던 행을 지운 행으로 남긴다
 * 시크릿 키는 암호화해 저장하고 응답에 내려주지 않는다
 */
class CenterTossKey extends BaseModel
{
    use HasFactory, SoftDeletes;

    /*
     * 받는 키의 앞부분. 결제위젯(widgets())을 띄우는 주문서형, 결제창형 연동 키 가운데 라이브 키만 받는다 (어느 서버에서나 같다).
     * 테스트 키(test_)는 로컬과 개발서버가 .env 에 두고 써서 받지 않는다. 운영서버에 테스트 키가 들어가면 돈을 받지 않고 예약이 생긴다.
     * API 개별 연동 키(live_ck_, live_sk_)로는 결제위젯이 뜨지 않아 받지 않는다
     */
    const CLIENT_KEY_PREFIX = 'live_gck_';

    const SECRET_KEY_PREFIX = 'live_gsk_';

    const KEY_MAX_LENGTH = 100;

    protected $guarded = ['id'];

    protected $casts = [
        'secret_key' => 'encrypted',
    ];

    protected $hidden = ['secret_key'];

    /*
     * 센터 키를 등록한다. 부르는 쪽이 트랜잭션 안에서 센터 행을 잡고 부른다 (같은 센터 등록이 동시에 와도 쓰는 키가 하나만 남게).
     * 다른 클라이언트 키를 쓰던 행은 지운다. 같은 클라이언트 키는 그 행의 시크릿 키를 바꾸고, 등록을 해제했던 키면 되살린다
     */
    public static function register(Center $center, string $clientKey, string $secretKey): static
    {
        static::query()->where('center_id', $center->id)->where('client_key', '!=', $clientKey)->delete();

        // MySQL 은 대소문자만 다른 키를 같은 값으로 찾는다. 대소문자를 고쳐 다시 넣은 키는 그 행을 넣은 값으로 바꾼다
        $tossKey = static::withTrashed()->firstOrNew(['center_id' => $center->id, 'client_key' => $clientKey]);
        $tossKey->client_key = $clientKey;
        $tossKey->secret_key = $secretKey;
        $tossKey->deleted_at = null;
        $tossKey->save();

        return $tossKey;
    }

    // 센터 키 등록을 해제한다. 지운 행으로 남아 그 키로 받은 결제를 환불한다
    public static function unregister(Center $center): void
    {
        static::query()->where('center_id', $center->id)->delete();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
