<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\CenterRequest;
use App\Http\Resources\CenterResource;
use App\Http\Resources\OwnerResource;
use App\Models\Center;
use App\Models\CenterFacility;
use App\Models\Owner;
use App\Services\BusinessNumberChecker;
use Illuminate\Support\Facades\DB;

// 대표 지점 목록, 고르기, 추가(헬스장 바꾸기 메뉴), 지금 센터 정보(왼쪽 메뉴, 설정 헬스장 정보)
class CenterController extends ApiController
{
    /** 가진 지점 목록. 가입한 첫 지점이 위이고 메뉴에 페이지가 없어 모두 내려준다. 이용요금을 결제하지 않은 지점은 메뉴가 구분해서 보여준다 (is_usable)
     */
    public function index()
    {
        $centers = Center::query()
            ->with('subscription.latestPayment')
            ->where('owner_id', auth()->id())
            ->orderBy('id')
            ->get();

        return CenterResource::collection($centers);
    }

    /** 지점 추가 (정해야할것 대표-2). 가입처럼 사업자 상태를 국세청에 확인하고 헬스장 코드를 발급한다.
     * 사업자 등록번호는 다른 지점과 같아도 받는다. 대표 전화, 소개, 사진은 가입처럼 설정 헬스장 정보에서 넣는다.
     * 운영 시간과 상담 시간은 Center 생성 이벤트가 만들고, 지금 센터를 새 지점으로 바꾼다
     */
    public function store(CenterRequest $request, BusinessNumberChecker $checker)
    {
        $data = $request->validated();

        $rejectedMessage = $checker->getRejectedMessage($data['business_number']);
        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }
        if (Center::isAlreadyRegistered($data['business_number'], $data['address'])) {
            return $this->failed(Center::ALREADY_REGISTERED_MESSAGE);
        }

        $owner = auth()->user();

        // 두 탭에서 동시에 눌러도 같은 지점이 두 번 생기지 않게 대표 행을 잡고 다시 본다
        $added = DB::transaction(function () use ($owner, $data) {
            Owner::query()->whereKey($owner->id)->lockForUpdate()->first();

            if (Center::isAlreadyRegistered($data['business_number'], $data['address'])) {
                return false;
            }

            $owner->addCenter($data);

            return true;
        });

        if (!$added) {
            return $this->failed(Center::ALREADY_REGISTERED_MESSAGE);
        }

        // 지점 고르기처럼 화면이 보낸 예전 센터 대신 새 지점을 돌려줘 대표 웹이 저장된 내 정보를 새 지점으로 바꾼다
        return $this->success(OwnerResource::make($owner->ignoreRequestedCenter()->load('center')));
    }

    /** 지금 센터 바꾸기. 가진 지점 중에서 고른다
     */
    public function select(Center $center)
    {
        $owner = auth()->user();

        if (!$owner->canUseCenter($center)) {
            return $this->failed('내 헬스장만 선택할 수 있습니다.');
        }

        $owner->update(['center_id' => $center->id]);

        // 화면이 보낸 예전 센터 대신 고른 센터를 돌려줘 대표 웹이 저장된 내 정보를 고른 센터로 바꾼다
        return $this->success(OwnerResource::make($owner->ignoreRequestedCenter()->load('center')));
    }

    /** 지금 센터 정보 (가입 코드, 회원 관리 수, 트레이너 관리 수, 편의시설)
     */
    public function show()
    {
        $center = $this->getCurrentCenterOrFail();

        // 회원 수는 지워지지 않은 명부 행, 트레이너 수는 상태와 상관없는 소속 행이다 (회원 관리, 트레이너 관리 전체 탭과 같은 기준)
        // 토스페이먼츠 키는 설정의 토스페이먼츠 결제 카드가 등록한 클라이언트 키를 보여준다 (toss_client_key)
        // 이용요금 구독은 요금 결제 화면으로 보낼지(이용할 수 없는 센터)와 결제 실패, 해지 예정 배너를 정한다
        $center->load(['facilities', 'tossKey', 'subscription.latestPayment'])->loadCount(['centerUsers', 'centerTrainers']);

        return $this->success(CenterResource::make($center));
    }

    // 예전 화면이 초대 문구(헬스장 코드)를 복사할 때 부른다. 기간은 늘리지 않는다
    public function renewTrainerInvite()
    {
        $center = $this->getCurrentCenterOrFail();

        // 그 코드로 가입할 수 없으면 거절해 복사 성공으로 보이지 않게 한다
        if ($center->trainer_invite_code !== null || $center->isTrainerInviteExpired()) {
            return $this->failed('초대 코드가 바뀌었거나 만료됐어요. 화면을 새로고침한 뒤 새 코드를 발급해 주세요.');
        }

        return $this->success(['expires_at' => $center->getTrainerInviteExpiresAt()?->format('Y-m-d H:i:s')]);
    }

    public function issueTrainerInviteCode()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->issueTrainerInviteCode();

        return $this->success(['code' => $center->trainer_invite_code, 'expires_at' => $center->trainer_invite_expires_at->format('Y-m-d H:i:s')]);
    }

    /** 지금 센터 체크인 QR 코드 다시 발급. 붙여 둔 QR 이 밖으로 퍼졌을 때 예전 QR 로는 체크인되지 않게 한다 (사용자 지시 11-30)
     */
    public function reissueCheckInCode()
    {
        $center = $this->getCurrentCenterOrFail();

        $center->update(['check_in_code' => Center::generateCheckInCode()]);

        return $this->success(CenterResource::make($center));
    }

    /** 지금 센터 정보 저장 (편의시설, 로고, 사진 포함). 요청에서 center_id 를 받지 않고 지금 센터만 고친다
     */
    public function update(CenterRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $data = $request->validated();

        DB::transaction(function () use ($center, $data) {
            // 같은 센터 저장이 동시에 들어와 편의시설 다시 만들기가 섞이면 unique (center_id, name) 에 걸리므로 센터 행을 잡아 줄을 세운다
            Center::query()->whereKey($center->id)->lockForUpdate()->first();

            $center->update(collect($data)->only(['name', 'contact', 'address', 'latitude', 'longitude', 'introduction'])->all());

            $this->syncFacilities($center, $data['facilities'] ?? []);

            $center->logoImg()->syncMedia($data['logo_img'] ?? null);
            $center->photoImgs()->syncMedia($data['photo_imgs'] ?? null);
        });

        return $this->success(CenterResource::make($center->load('facilities')));
    }

    /*
     * 편의시설을 보낸 이름 배열(화면 칩 순서) 그대로 다시 만든다. order 는 배열 순서대로 1부터 준다 (작은 값이 먼저).
     * 이름으로 찾아 고치면 MySQL(utf8mb4_unicode_ci)이 gx 와 GX 를 같은 값으로 봐서 대소문자만 바꾼 이름이 반영되지 않는다.
     * 편의시설을 가리키는 모델이 없어 행을 지우고 다시 만들어도 된다
     */
    private function syncFacilities(Center $center, array $names): void
    {
        CenterFacility::query()->where('center_id', $center->id)->delete();

        collect($names)->values()->each(fn (string $name, int $index) => CenterFacility::query()->create([
            'center_id' => $center->id,
            'name' => $name,
            'order' => $index + 1,
        ]));
    }
}
