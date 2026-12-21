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

class TrainerProfileController extends ApiController
{
    public function show()
    {
        $trainer = auth()->user();

        return $this->success(TrainerDetailResource::make($trainer->loadTrainerDetail($trainer->getRespondedCenterId())));
    }

    public function update(TrainerProfileRequest $request)
    {
        $data = $request->validated();
        $trainer = auth()->user();
        $certificateRows = collect($data['certificates'] ?? []);
        $keptCertificateIds = $certificateRows->pluck('id')->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->values();

        $isSaved = DB::transaction(function () use ($data, $trainer, $certificateRows, $keptCertificateIds) {
            $trainerProfile = TrainerProfile::query()->where('trainer_id', $trainer->id)->lockForUpdate()->firstOrFail();
            $myCertificates = $trainerProfile->certificates()->get()->keyBy('id');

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

        $trainer = Trainer::query()->findOrFail($trainer->id);

        return $this->success(TrainerDetailResource::make($trainer->loadTrainerDetail($trainer->getRespondedCenterId())));
    }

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
