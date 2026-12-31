<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Services\Notifier;
use App\Enums\LocationUsageType;
use App\Http\Requests\InquiryRequest;
use App\Http\Resources\CenterResource;
use App\Http\Resources\InquiryResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Inquiry;
use App\Models\LocationUsage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 회원 문의/건의(헬스장 카드, 헬스장변경 시트, 접수하기)와 문의내역. 문의는 지금 센터가 아니어도 회원과 이어진 명부 행이 있는 센터에 접수한다 (00 공통 규칙 지금 센터의 예외).
 * 헬스장변경 시트는 문의 받을 센터만 고르고 지금 센터(users.center_id)를 바꾸지 않는다 (정해야할것 14-A)
 */
class InquiryController extends ApiController
{
    /** 문의할 헬스장 목록. 헬스장 카드는 첫 행인 지금 센터로 시작한다. 회원과 이어진 명부 행이 있는 센터를 지금 센터 먼저, 나머지는 가입이 최근인 센터부터 페이지 없이 준다.
     * 지운 명부 행, 지운 센터, 이용할 수 없는 센터(Center::isUsable)는 빠진다. 거리와 영업시간은 02 센터 목록과 같은 방법이다
     */
    public function centers(InquiryRequest $request)
    {
        $user = auth()->user();
        [$latitude, $longitude] = $request->getLocation();

        if (!LocationUsage::record(LocationUsageType::CENTER_DISTANCES, $latitude)) {
            [$latitude, $longitude] = [null, null];
        }
        $linkedQuery = fn (Builder $centerUserQuery) => $centerUserQuery->where('user_id', $user->id);
        // 화면이 보낸 센터, 보내지 않았으면 저장된 지금 센터 (00 공통 규칙 지금 센터)
        $currentCenterId = $user->getCurrentCenterId();

        $centers = Center::query()
            ->whereUsable()
            ->whereHas('centerUsers', $linkedQuery)
            ->withMax(['centerUsers as last_joined_on' => $linkedQuery], 'joined_on')
            ->with(['operationHours', 'todayOperationHour'])
            ->when($currentCenterId !== null, fn (Builder $currentQuery) => $currentQuery->orderByRaw('centers.id = ? desc', [$currentCenterId]))
            ->orderByDesc('last_joined_on')
            ->orderBy('id')
            ->get();

        $centers->each(fn (Center $center) => $center->distance = $center->distanceFrom($latitude, $longitude));

        return $this->success(CenterResource::collection($centers));
    }

    /** 문의내역 숫자 칸 (전체 문의, 답변완료, 확인중). 문의내역과 같은 범위(이어진 모든 명부 행)로 센다
     */
    public function summary()
    {
        $inquiryQuery = fn () => Inquiry::query()->whereWrittenBy(auth()->user());

        return $this->success([
            'total_count' => $inquiryQuery()->count(),
            'answered_count' => $inquiryQuery()->answered()->count(),
            'pending_count' => $inquiryQuery()->pending()->count(),
        ]);
    }

    /** 문의내역. 지금 센터로 거르지 않고 이어진 모든 명부 행의 문의를 최신순으로 준다.
     * 지금 센터가 아닌 센터로 접수한 문의도 문의 완료 모달의 내역 보기에서 보여야 하기 때문이다
     */
    public function index(InquiryRequest $request)
    {
        $inquiries = Inquiry::query()
            ->whereWrittenBy(auth()->user())
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return InquiryResource::collection($inquiries);
    }

    /** 접수하기. 고른 센터에 로그인한 회원과 이어진 명부 행이 있어야 하고, 없으면 명부 행을 새로 만들지 않고 막는다
     * (문의 한 번으로 그 센터 대표 웹 회원 관리에 회원이 생기지 않게). 대표에게 보내는 알림은 없다 (대표 웹에 알림 화면이 없다)
     */
    public function store(InquiryRequest $request)
    {
        $data = $request->validated();
        // 지운 센터는 문의할 헬스장 목록에도 없다
        $center = Center::query()->find($data['center_id']);
        $centerUser = $center
            ? CenterUser::query()->where('center_id', $center->id)->where('user_id', auth()->id())->first()
            : null;

        if (!$centerUser) {
            return $this->failed(Center::NOT_SELECTED_MESSAGE);
        }

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        $inquiry = DB::transaction(function () use ($data, $request, $centerUser, $center) {
            /*
             * 대표의 명부 삭제와 줄을 서게 명부 행을 잡고 지워지지 않았는지 다시 본다 (지운 행이면 접수하지 않는다).
             * 잠그는 순서는 명부 행, 센터다. 문의를 넣으면 외래 키 검사가 센터 행에 공유 잠금을 거는데 명부 행을 먼저 잡아 두어 체크인, 상담 신청과 같은 순서가 된다
             */
            if (!CenterUser::query()->lockForUpdate()->find($centerUser->id)) {
                return null;
            }

            $inquiry = Inquiry::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'type' => $data['type'],
                'title' => $data['title'],
                'description' => $data['description'],
                'is_anonymous' => $request->boolean('is_anonymous') ? 1 : 0,
            ]);

            $inquiry->photoImgs()->syncMedia($data['photo_imgs'] ?? null);

            Notifier::sendToOwner($center, NotificationType::OWNER_INQUIRY_RECEIVED, "{$inquiry->title} 문의가 도착했습니다.", $inquiry->is_anonymous ? '익명' : $centerUser->name, $inquiry);

            return $inquiry;
        });

        if (!$inquiry) {
            return $this->failed(Center::NOT_SELECTED_MESSAGE);
        }

        return $this->success(InquiryResource::make($inquiry->refresh()->load('center')));
    }
}
