<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\TrainerProfileRequest;
use App\Http\Resources\TrainerDetailResource;
use App\Models\Trainer;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// 트레이너 내 프로필과 프로필편집 (자격증 시트, 경력 시트). 소속센터 시트는 02 의 근무 센터 목록과 지금 센터 바꾸기를 쓴다
class TrainerProfileController extends ApiController
{
    /** 내 프로필 (회원이 보는 트레이너 프로필과 같은 모양). 소속 센터 is_current 는 트레이너의 지금 센터(내 정보 응답의 center_id) 기준이다. 센터 없이도 연다
     */
    public function show()
    {
        $trainer = auth()->user();

        return $this->success(TrainerDetailResource::make($trainer->loadTrainerDetail($trainer->getRespondedCenterId())));
    }

    /*
     * 프로필 저장. 경력은 년차를 시작한 해로 바꿔 넣고, 자격증은 보낸 목록으로 맞춘다 (id 가 있으면 고치고, 없으면 만들고, 보내지 않은 내 자격증은 지운다).
     * 인증된 자격증의 이름, 발행처, 취득연도가 바뀌면 인증이 풀린다 (정해야할것 06-8). 대표 사진은 계정 img, 사진 칸은 프로필 photo_imgs 에 맞춘다.
     * 전문분야, 자격증, 대표 사진, 사진 칸은 요청에 없으면 그대로 두고 빈 값(FormData 빈 글자는 null 로 온다)이면 비운다 (정해야할것 06-10).
     * 일부 값만 보내는 요청이 보내지 않은 값을 지우지 않게 하려는 것이다. 프로필편집 화면은 전문분야를 늘 같이 보낸다 (정해야할것 06-1)
     */
    public function update(TrainerProfileRequest $request)
    {
        $data = $request->validated();
        $trainer = auth()->user();
        $certificateRows = collect($data['certificates'] ?? []);
        $keptCertificateIds = $certificateRows->pluck('id')->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->values();

        $isSaved = DB::transaction(function () use ($data, $trainer, $certificateRows, $keptCertificateIds) {
            // 같은 트레이너의 저장이 동시에 와서 자격증 맞추기가 섞이지 않게 프로필 행을 잡는다
            $trainerProfile = TrainerProfile::query()->where('trainer_id', $trainer->id)->lockForUpdate()->firstOrFail();
            $myCertificates = $trainerProfile->certificates()->get()->keyBy('id');

            // 다른 트레이너의 자격증 id 가 섞여 있으면 아무것도 바꾸지 않는다
            if ($keptCertificateIds->contains(fn (int $id) => !$myCertificates->has($id))) {
                return false;
            }

            $trainerProfile->update([
                'career_started_year' => TrainerProfile::toCareerStartedYear(isset($data['career_years']) ? (int) $data['career_years'] : null),
                'introduction' => $data['introduction'] ?? null,
                'one_line_introduction' => $data['one_line_introduction'] ?? null,
                ...(array_key_exists('specialties', $data) ? ['specialties' => $data['specialties'] ?: null] : []),
            ]);

            if (array_key_exists('certificates', $data)) {
                self::syncCertificates($trainerProfile, $myCertificates, $certificateRows, $keptCertificateIds->all());
            }

            if (array_key_exists('img', $data)) {
                $trainer->img()->syncMedia($data['img']);
            }

            if (array_key_exists('photo_imgs', $data)) {
                $trainerProfile->photoImgs()->syncMedia($data['photo_imgs']);
            }

            return true;
        });

        if (!$isSaved) {
            return $this->failed(TrainerCertificate::NOT_FOUND_MESSAGE);
        }

        // 미디어를 다시 읽게 새로 읽어 내 프로필과 같은 모양으로 돌려준다
        $trainer = Trainer::query()->findOrFail($trainer->id);

        return $this->success(TrainerDetailResource::make($trainer->loadTrainerDetail($trainer->getRespondedCenterId())));
    }

    // 보낸 자격증 목록으로 맞춘다. $myCertificates 는 id 로 찾은 이 프로필의 자격증, $keptIds 는 보낸 행의 id 다
    private static function syncCertificates(TrainerProfile $trainerProfile, Collection $myCertificates, Collection $certificateRows, array $keptIds): void
    {
        $myCertificates->except($keptIds)->each(fn (TrainerCertificate $certificate) => $certificate->delete());

        foreach ($certificateRows as $row) {
            $values = Arr::only($row, TrainerCertificate::VERIFIED_FIELDS);

            if (!isset($row['id'])) {
                $trainerProfile->certificates()->create($values);

                continue;
            }

            $certificate = $myCertificates[(int) $row['id']]->fill($values);

            if ($certificate->isDirty(TrainerCertificate::VERIFIED_FIELDS)) {
                $certificate->verified_at = null;
            }

            $certificate->save();
        }
    }
}
