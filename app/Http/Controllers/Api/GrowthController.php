<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\GrowthRequest;
use App\Http\Resources\MemberGrowthResource;
use App\Models\User;
use App\Services\MemberGrowth;

/*
 * 회원 성장: 출석으로 쌓는 경험치와 칭호 (Figma 수정본 12-04, MemberGrowth). 경험치와 칭호는 계정 단위라 지금 센터가 없어도 준다. 출석은 지금 센터 것
 */
class GrowthController extends ApiController
{
    /** 홈 출석과 칭호 요약, 체크인 나의 성장 바로가기, 나의 성장, 칭호 보관함, 마이가 같이 쓴다
     */
    public function show()
    {
        $user = auth()->user();

        return $this->success(MemberGrowthResource::make(['user' => $user, 'growth' => $this->getGrowth($user)]));
    }

    /** 대표 칭호 변경 (칭호 보관함). 얻은 칭호만 고를 수 있다
     */
    public function updateRepresentativeTitle(GrowthRequest $request)
    {
        /** @var User $user */
        $user = auth()->user();
        $growth = $this->getGrowth($user);

        if (!$growth->hasEarned($request->representative_title)) {
            return $this->failed('아직 얻지 않은 칭호입니다.');
        }

        $user->update(['representative_title' => $request->representative_title]);

        return $this->success(MemberGrowthResource::make(['user' => $user, 'growth' => $growth]));
    }

    // 지점을 옮기면 출석은 처음부터 센다. 지금 센터가 없으면 0
    private function getGrowth(User $user): MemberGrowth
    {
        return MemberGrowth::of($user, null, $user->getCurrentCenter()?->id ?? 0);
    }
}
