<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConsentDocument;
use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\CenterTrainerRequest;
use App\Http\Resources\CenterTrainerResource;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

// 트레이너 근무 센터 (헬스장 관리, 헬스장 추가 코드와 검색, 소속센터 시트). 헬스장 가입 코드가 맞으면 대표 승인 없이 바로 ACTIVE 로 소속된다 (정해야할것 02-I)
class CenterTrainerController extends ApiController
{
    const NOT_MY_CENTER_MESSAGE = '내 근무 센터만 삭제할 수 있습니다.';

    const NOT_MY_CENTER_MESSAGE_FOR_CONSENT = '소속된 헬스장이 아닙니다.';

    /** 근무 센터 목록. 퇴사 처리된 소속과 지워진 센터는 빼고 최근에 더한 것부터 모두 내려준다. 이용이 끝난 센터도 넣고 구분해서 보여준다 (center.is_usable)
     */
    public function index()
    {
        $centerTrainers = CenterTrainer::query()
            ->with('center.subscription')
            ->where('trainer_id', auth()->id())
            ->where('status', '!=', CenterTrainerStatus::RESIGNED)
            ->whereCenterNotDeleted()
            ->latest()
            ->latest('id')
            ->get();

        return CenterTrainerResource::collection($centerTrainers);
    }

    /** 헬스장 가입 코드로 근무 센터 추가. 검색으로 고른 센터(center_id)가 같이 오면 코드가 그 센터 코드일 때만 더한다
     * 지금 센터가 비어 있으면 그 센터가 지금 센터가 된다
     */
    public function store(CenterTrainerRequest $request)
    {
        $isAgreed = $request->boolean('agrees.third_party');

        $code = StringUtils::normalizeCode($request->code);
        $center = Center::findByTrainerInviteCode($code);

        if (!$center) {
            return $this->failed(Center::isReplacedTrainerInviteCode($code) ? Center::TRAINER_INVITE_EXPIRED_MESSAGE : '헬스장 코드를 다시 확인해주세요.');
        }

        if ($request->filled('center_id') && $center->id !== (int) $request->center_id) {
            return $this->failed('선택하신 헬스장의 가입 코드가 아닙니다.');
        }

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        if ($center->isTrainerInviteExpired()) {
            return $this->failed(Center::TRAINER_INVITE_EXPIRED_MESSAGE);
        }

        $result = DB::transaction(function () use ($center, $code, $isAgreed) {
            // 같은 트레이너의 동시 요청이 줄을 서게 계정 행을 잡는다. 뒤 요청은 앞 요청이 만든 소속을 보고 막힌다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());

            // 관리자 센터 삭제와 줄을 서게 센터 행도 잡는다. 그 사이 지워졌으면 더하지 않는다
            $lockedCenter = Center::query()->whereKey($center->id)->lockForUpdate()->first();

            if (!$lockedCenter) {
                return '헬스장을 찾을 수 없습니다.';
            }

            // 코드를 확인한 뒤 대표가 새 코드를 발급했으면 받지 않는다
            if (strcasecmp($lockedCenter->trainer_invite_code ?? $lockedCenter->code, $code) !== 0 || $lockedCenter->isTrainerInviteExpired()) {
                return Center::TRAINER_INVITE_EXPIRED_MESSAGE;
            }

            $existingCenterTrainer = CenterTrainer::query()
                ->where('center_id', $center->id)
                ->where('trainer_id', $trainer->id)
                ->first();

            // 대표가 정한 퇴사를 트레이너가 되돌리지 못하게 다시 추가를 막는다 (정해야할것 02-E)
            if ($existingCenterTrainer?->status === CenterTrainerStatus::RESIGNED) {
                return '퇴사 처리된 헬스장입니다. 대표님께 문의해주세요.';
            }

            if ($existingCenterTrainer) {
                return '이미 근무 중인 헬스장입니다.';
            }

            // 소속을 등록하려면 그 지점에 개인정보를 제공하는 데 동의해야 한다
            if (!$isAgreed) {
                return '헬스장에 개인정보를 제공하는 데 동의해주세요.';
            }

            $trainer->recordConsent(ConsentDocument::CENTER_THIRD_PARTY, $center->id);

            $centerTrainer = CenterTrainer::query()->create([
                'center_id' => $center->id,
                'trainer_id' => $trainer->id,
                'status' => CenterTrainerStatus::ACTIVE,
                'joined_on' => today()->toDateString(),
            ]);

            CenterTrainer::reassignCurrentCenter($trainer);

            return $centerTrainer;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterTrainerResource::make($result->load('center.subscription')));
    }

    /** 지점 개인정보 제공 동의 철회. 그 지점의 퇴사로 처리한다 (행은 남아 대표가 지난 수업과 정산을 본다)
     * 대표가 이미 퇴사 처리했으면 철회만 남긴다
     */
    public function withdrawConsent(int $center)
    {
        $rejectedMessage = DB::transaction(function () use ($center) {
            // 추가, 삭제, 대표의 소속 변경과 줄을 서게 계정 행을 먼저 잡는다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $centerTrainer = CenterTrainer::query()->with('center.subscription')->where('center_id', $center)->where('trainer_id', $trainer->id)->first();

            if (!$centerTrainer) {
                return self::NOT_MY_CENTER_MESSAGE_FOR_CONSENT;
            }

            if ($centerTrainer->status !== CenterTrainerStatus::RESIGNED) {
                // 이용요금 결제가 끝난 센터는 수업을 끝내거나 신청에 응답할 수 없어 막지 않는다 (근무 센터 삭제와 같다)
                if ($centerTrainer->center->isUsable()) {
                    if ($centerTrainer->hasUnfinishedLesson()) {
                        return '예정된 수업이 있어 철회할 수 없어요. 수업을 먼저 정리해 주세요.';
                    }

                    if ($centerTrainer->hasAwaitingBooking()) {
                        return '대기 중인 예약 신청이 있어 철회할 수 없어요. 신청에 먼저 답해 주세요.';
                    }
                }

                $centerTrainer->status = CenterTrainerStatus::RESIGNED;
            }

            // 지점 동의 기록이 없는 예전 소속도 되돌리지 못하게 소속 행에도 남긴다
            $centerTrainer->consent_withdrawn_at = now();
            $centerTrainer->save();

            $trainer->withdrawConsent(ConsentDocument::CENTER_THIRD_PARTY, $center);
            CenterTrainer::reassignCurrentCenter($trainer);

            return null;
        });

        return $rejectedMessage ? $this->failed($rejectedMessage) : $this->success();
    }

    /** 근무 센터 삭제 (행 삭제). 그 센터의 PT 상품, 이용권, 회원 연결은 그대로 둔다
     */
    public function destroy(CenterTrainer $centerTrainer)
    {
        if ($centerTrainer->trainer_id !== auth()->id()) {
            return $this->failed(self::NOT_MY_CENTER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerTrainer) {
            // 같은 트레이너의 추가, 삭제와 관리자, 대표의 소속 변경이 줄을 서게 계정 행을 잡고, 잡은 뒤 다시 읽은 값으로 확인하고 지금 센터를 정한다
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $centerTrainer = CenterTrainer::query()->findOrFail($centerTrainer->id);

            // 퇴사 처리된 소속을 지우고 다시 추가해서 퇴사를 풀지 못하게 한다 (정해야할것 02-E)
            if ($centerTrainer->status === CenterTrainerStatus::RESIGNED) {
                return self::NOT_MY_CENTER_MESSAGE;
            }

            // 이용요금 결제가 끝난 센터는 트레이너가 수업을 끝내거나 신청에 응답할 수 없어 남아 있어도 지운다. 대기 신청은 서버가 반려한다 (CloseEndedCenter)
            $isCenterUsable = $centerTrainer->center->isUsable();

            if ($isCenterUsable && $centerTrainer->hasUnfinishedLesson()) {
                return '예정된 수업이 있는 헬스장은 삭제할 수 없습니다.';
            }

            // 예약 시각이 지나지 않은 대기 신청도 막는다. 지우면 그 신청이 회원 신청내역에 대기로 남은 채 그 시간도 계속 막힌다. 반려하거나 수락한 뒤 지운다
            if ($isCenterUsable && $centerTrainer->hasAwaitingBooking()) {
                return '대기 중인 예약 신청이 있는 헬스장은 삭제할 수 없습니다.';
            }

            $centerTrainer->delete();
            // 본인이 지운 지점은 제3자 제공 동의를 철회한 것으로 남긴다. 다시 추가하면 새로 동의를 받는다
            $trainer->withdrawConsent(ConsentDocument::CENTER_THIRD_PARTY, $centerTrainer->center_id);
            CenterTrainer::reassignCurrentCenter($trainer);

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
