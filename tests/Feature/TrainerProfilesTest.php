<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\TrainerSpecialty;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Trainer;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

class TrainerProfilesTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Trainer $kimMinsu;

    private TrainerProfile $kimMinsuProfile;

    private TrainerCertificate $sportsInstructor;

    private TrainerCertificate $nsca;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], [
            'career_started_year' => 2019,
            'specialties' => [TrainerSpecialty::REHAB],
            'introduction' => '8년차 트레이너 김민수입니다.',
            'one_line_introduction' => '튼튼한 하체를 만들어드릴게요',
        ]);
        $this->kimMinsuProfile = $this->kimMinsu->trainerProfile;

        $this->sportsInstructor = TrainerCertificate::factory()->verified()->create([
            'trainer_profile_id' => $this->kimMinsuProfile->id,
            'name' => '생활스포츠지도사 2급',
            'issuer' => '문화체육관광부',
            'acquired_year' => 2018,
        ]);
        $this->nsca = TrainerCertificate::factory()->create([
            'trainer_profile_id' => $this->kimMinsuProfile->id,
            'name' => 'NSCA-CSCS',
            'issuer' => 'NSCA',
            'acquired_year' => 2019,
        ]);
    }

    private function profileForm(array $data = []): array
    {
        return [
            'career_years' => 8,
            'specialties' => [TrainerSpecialty::REHAB],
            'introduction' => '8년차 트레이너 김민수입니다.',
            'one_line_introduction' => '튼튼한 하체를 만들어드릴게요',
            'certificates' => [
                self::certificateRow($this->sportsInstructor),
                self::certificateRow($this->nsca),
            ],
            ...$data,
        ];
    }

    private static function certificateRow(TrainerCertificate $certificate, array $values = []): array
    {
        return ['id' => $certificate->id, 'name' => $certificate->name, 'issuer' => $certificate->issuer, 'acquired_year' => $certificate->acquired_year, ...$values];
    }

    private function updateProfile(array $data, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', '/api/trainer/profile', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_프로필을_저장할_수_있다()
    {
        $response = $this->updateProfile($this->profileForm([
            'career_years' => 9,
            'specialties' => [TrainerSpecialty::REHAB, TrainerSpecialty::BODY_PROFILE],
            'introduction' => '9년차 트레이너 김민수입니다. 하체 재활과 통증 케어를 전문으로 합니다.',
            'one_line_introduction' => '바른 자세부터 함께해요',
            'img' => UploadedFile::fake()->image('trainer_photo_1.png'),
            'photo_imgs' => [UploadedFile::fake()->image('photo1.png'), UploadedFile::fake()->image('photo2.png')],
        ]))->assertStatus(200);

        $response->assertJsonPath('data.id', $this->kimMinsu->id)
            ->assertJsonPath('data.trainer_profile.career_years', 9)
            ->assertJsonPath('data.trainer_profile.specialties', [TrainerSpecialty::REHAB, TrainerSpecialty::BODY_PROFILE])
            ->assertJsonPath('data.trainer_profile.one_line_introduction', '바른 자세부터 함께해요')
            ->assertJsonPath('data.img.name', 'trainer_photo_1.png')
            ->assertJsonCount(2, 'data.trainer_profile.certificates')
            ->assertJsonCount(1, 'data.centers');
        $this->assertEquals(['photo1.png', 'photo2.png'], collect($response->json('data.trainer_profile.photo_imgs'))->pluck('name')->all());

        $this->kimMinsuProfile->refresh();
        $this->assertEquals('9년차 트레이너 김민수입니다. 하체 재활과 통증 케어를 전문으로 합니다.', $this->kimMinsuProfile->introduction);
        $this->assertEquals(2018, $this->kimMinsuProfile->career_started_year);

        $keptPhoto = $response->json('data.trainer_profile.photo_imgs.1');
        $response = $this->updateProfile($this->profileForm([
            'img' => $response->json('data.img'),
            'photo_imgs' => [$keptPhoto, UploadedFile::fake()->image('photo3.png')],
        ]))->assertStatus(200);

        $this->assertEquals(['photo2.png', 'photo3.png'], collect($response->json('data.trainer_profile.photo_imgs'))->pluck('name')->all());
        $this->assertEquals($keptPhoto['id'], $response->json('data.trainer_profile.photo_imgs.0.id'));
        $response->assertJsonPath('data.img.name', 'trainer_photo_1.png');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_프로필을_저장할_때_보내지_않은_목록은_그대로_둔다()
    {
        $this->kimMinsu->img()->syncMedia(UploadedFile::fake()->image('trainer_photo_1.png'));
        $this->kimMinsuProfile->photoImgs()->syncMedia([UploadedFile::fake()->image('photo1.png')]);

        $response = $this->updateProfile(collect($this->profileForm(['introduction' => '바꾼 소개']))->except(['specialties', 'certificates'])->all())->assertStatus(200);

        $response->assertJsonPath('data.trainer_profile.introduction', '바꾼 소개')
            ->assertJsonPath('data.trainer_profile.specialties', [TrainerSpecialty::REHAB])
            ->assertJsonPath('data.img.name', 'trainer_photo_1.png')
            ->assertJsonPath('data.trainer_profile.photo_imgs.0.name', 'photo1.png')
            ->assertJsonCount(2, 'data.trainer_profile.certificates');
        $this->assertNotNull($this->sportsInstructor->fresh()->verified_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_프로필을_저장할_때_빈_값으로_보낸_목록을_비운다()
    {
        $this->kimMinsu->img()->syncMedia(UploadedFile::fake()->image('trainer_photo_1.png'));
        $this->kimMinsuProfile->photoImgs()->syncMedia([UploadedFile::fake()->image('photo1.png')]);

        $this->updateProfile($this->profileForm(['specialties' => '', 'certificates' => '', 'img' => '', 'photo_imgs' => '']))->assertStatus(200)
            ->assertJsonPath('data.trainer_profile.specialties', null)
            ->assertJsonPath('data.trainer_profile.certificates', [])
            ->assertJsonPath('data.img', null)
            ->assertJsonPath('data.trainer_profile.photo_imgs', []);

        $this->assertEquals(0, $this->kimMinsuProfile->certificates()->count());
        $this->assertCount(0, $this->kimMinsu->fresh()->getMedia('img'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_경력을_년차로_저장하면_시작한_해로_남는다()
    {
        $this->updateProfile($this->profileForm(['career_years' => 8]))->assertStatus(200)->assertJsonPath('data.trainer_profile.career_years', 8);

        $this->assertEquals(2019, $this->kimMinsuProfile->fresh()->career_started_year);

        $this->updateProfile($this->profileForm(['career_years' => null]))->assertStatus(200)->assertJsonPath('data.trainer_profile.career_years', null);
        $this->assertNull($this->kimMinsuProfile->fresh()->career_started_year);

        $this->updateProfile($this->profileForm(['career_years' => 0]))->assertStatus(422)->assertJsonValidationErrors('career_years');
        $this->updateProfile($this->profileForm(['career_years' => 51]))->assertStatus(422)->assertJsonValidationErrors('career_years');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자격증을_더하고_지울_수_있다()
    {
        $response = $this->updateProfile($this->profileForm([
            'certificates' => [
                self::certificateRow($this->sportsInstructor),
                ['name' => 'NASM-CPT', 'issuer' => 'NASM', 'acquired_year' => 2021],
            ],
        ]))->assertStatus(200);

        $this->assertEquals(['NASM-CPT', '생활스포츠지도사 2급'], collect($response->json('data.trainer_profile.certificates'))->pluck('name')->all());
        $this->assertFalse(TrainerCertificate::query()->whereKey($this->nsca->id)->exists());
        $this->assertTrue(TrainerCertificate::query()->where('trainer_profile_id', $this->kimMinsuProfile->id)->where('name', 'NASM-CPT')->whereNull('verified_at')->exists());

        $this->updateProfile($this->profileForm(['certificates' => null]))->assertStatus(200)->assertJsonPath('data.trainer_profile.certificates', []);
        $this->assertEquals(0, $this->kimMinsuProfile->certificates()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_인증된_자격증_내용을_바꾸면_인증이_풀린다()
    {
        $verifiedAt = $this->sportsInstructor->verified_at;

        $this->updateProfile($this->profileForm())->assertStatus(200);
        $this->assertEquals($verifiedAt, $this->sportsInstructor->fresh()->verified_at);

        foreach (['name' => '생활스포츠지도사 1급', 'issuer' => '국민체육진흥공단', 'acquired_year' => 2017] as $field => $value) {
            $this->sportsInstructor->update(['verified_at' => $verifiedAt]);

            $this->updateProfile($this->profileForm([
                'certificates' => [self::certificateRow($this->sportsInstructor, [$field => $value]), self::certificateRow($this->nsca)],
            ]))->assertStatus(200);

            $this->assertNull($this->sportsInstructor->fresh()->verified_at, $field);
            $this->assertEquals($value, $this->sportsInstructor->fresh()->{$field});
            $this->sportsInstructor->update(['name' => '생활스포츠지도사 2급', 'issuer' => '문화체육관광부', 'acquired_year' => 2018]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 프로필_편집을_연_사이_관리자가_지운_자격증으로는_저장하지_않고_다시_열라고_알린다()
    {
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/trainer-certificates', ['ids' => [$this->nsca->id]])->assertStatus(200);

        $this->updateProfile($this->profileForm(['introduction' => '바뀌면 안 되는 소개']))
            ->assertStatus(403)
            ->assertJsonPath('message', '자격증을 찾을 수 없습니다. 프로필 편집을 다시 열어주세요.');
        $this->assertNotEquals('바뀌면 안 되는 소개', $this->kimMinsuProfile->fresh()->introduction);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_자격증을_고칠_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $otherCertificate = TrainerCertificate::factory()->verified()->create(['trainer_profile_id' => $leeJiwon->trainerProfile->id, 'name' => 'NASM-CPT']);

        $this->updateProfile($this->profileForm([
            'introduction' => '바뀌면 안 되는 소개',
            'certificates' => [self::certificateRow($otherCertificate, ['name' => '바꾼 이름'])],
        ]))->assertStatus(403)->assertJsonPath('message', TrainerCertificate::NOT_FOUND_MESSAGE);

        $this->assertEquals('NASM-CPT', $otherCertificate->fresh()->name);
        $this->assertNotNull($otherCertificate->fresh()->verified_at);

        $this->assertEquals('8년차 트레이너 김민수입니다.', $this->kimMinsuProfile->fresh()->introduction);
        $this->assertEquals(2, $this->kimMinsuProfile->certificates()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_소개를_200자보다_길게_저장할_수_없다()
    {
        $this->updateProfile($this->profileForm(['introduction' => Str::repeat('가', 201)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('introduction');

        $this->updateProfile($this->profileForm(['introduction' => Str::repeat('가', 200)]))->assertStatus(200);

        $this->updateProfile($this->profileForm(['one_line_introduction' => Str::repeat('가', 81)]))->assertStatus(422)->assertJsonValidationErrors('one_line_introduction');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_소개의_줄바꿈은_한_글자로_세고_LF_로_저장한다()
    {
        $introduction = Str::repeat("가나다라마바사아자\r\n", 20);

        $this->updateProfile($this->profileForm(['introduction' => $introduction]))->assertStatus(200);

        $savedIntroduction = $this->kimMinsuProfile->fresh()->introduction;
        $this->assertEquals(rtrim(Str::replace("\r\n", "\n", $introduction)), $savedIntroduction);
        $this->assertEquals(199, mb_strlen($savedIntroduction));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_전문분야와_자격증을_정해진_값으로만_저장할_수_있다()
    {
        $this->updateProfile($this->profileForm(['specialties' => ['YOGA']]))->assertStatus(422)->assertJsonValidationErrors('specialties.0');

        $this->updateProfile($this->profileForm(['certificates' => [['name' => 'NASM-CPT', 'issuer' => 'NASM', 'acquired_year' => 2027]]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('certificates.0.acquired_year');

        $photos = collect(range(1, 11))->map(fn (int $index) => UploadedFile::fake()->image("photo{$index}.png"))->all();
        $this->updateProfile($this->profileForm(['photo_imgs' => $photos]))->assertStatus(422)->assertJsonValidationErrors('photo_imgs');

        $this->updateProfile($this->profileForm(['img' => UploadedFile::fake()->create('photo.php', 10, 'application/x-php')]))->assertStatus(422)->assertJsonValidationErrors('img');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_프로필_저장_API를_쓸_수_없다()
    {
        $this->actingAs($this->user)->json('patch', '/api/trainer/profile', $this->profileForm())->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->assertEquals('8년차 트레이너 김민수입니다.', $this->kimMinsuProfile->fresh()->introduction);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_프로필_목록을_조회할_수_있다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2022, 'specialties' => [TrainerSpecialty::DIET]]);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->actingAs($this->admin, 'admin');

        $rows = collect($this->json('get', '/api/admin/trainer-profiles')->assertStatus(200)->assertJsonPath('meta.total', 3)->json('data'));
        $this->assertEquals(['박정호', '이지원', '김민수'], $rows->pluck('trainer.name')->all());

        $this->json('get', '/api/admin/trainer-profiles', ['word' => '지원'])->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.trainer_id', $leeJiwon->id);
        $this->json('get', '/api/admin/trainer-profiles', ['specialty' => TrainerSpecialty::REHAB])->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.trainer_id', $this->kimMinsu->id);
        $this->json('get', '/api/admin/trainer-profiles', ['career_range' => 'four_to_seven'])->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.trainer_id', $leeJiwon->id);

        $sorted = $this->json('get', '/api/admin/trainer-profiles', ['order_by' => 'career_started_year', 'order_direction' => 'asc', 'per_page' => 2])->assertStatus(200);
        $sorted->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);

        $this->json('get', '/api/admin/trainer-profiles', ['order_by' => 'introduction'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->assertNotNull($parkJungho->trainerProfile);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_프로필을_조회할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}")->assertStatus(200)
            ->assertJsonPath('data.trainer.name', '김민수')
            ->assertJsonPath('data.career_years', 8)
            ->assertJsonPath('data.certificates.0.name', 'NSCA-CSCS')
            ->assertJsonPath('data.certificates.1.name', '생활스포츠지도사 2급');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_프로필을_수정할_수_있다()
    {
        $response = $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}", [
            'career_started_year' => 2018,
            'specialties' => [TrainerSpecialty::CROSSFIT],
            'introduction' => '관리자가 고친 소개',
            'one_line_introduction' => '관리자가 고친 한 줄 소개',
            'photo_imgs' => [UploadedFile::fake()->image('photo1.png')],
        ])->assertStatus(200);

        $response->assertJsonPath('data.career_years', 9)->assertJsonPath('data.photo_imgs.0.name', 'photo1.png');

        $this->kimMinsuProfile->refresh();
        $this->assertEquals([2018, [TrainerSpecialty::CROSSFIT], '관리자가 고친 소개', '관리자가 고친 한 줄 소개'], [
            $this->kimMinsuProfile->career_started_year, $this->kimMinsuProfile->specialties, $this->kimMinsuProfile->introduction, $this->kimMinsuProfile->one_line_introduction,
        ]);
        $this->assertEquals($this->kimMinsu->id, $this->kimMinsuProfile->trainer_id);
        $this->assertEquals(2, $this->kimMinsuProfile->certificates()->count());

        $this->json('patch', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}", ['career_started_year' => 18])->assertStatus(422)->assertJsonValidationErrors('career_started_year');

        foreach ([now()->year + 1, now()->year - TrainerProfile::MAX_CAREER_YEARS] as $outOfRangeYear) {
            $response = $this->json('patch', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}", ['career_started_year' => $outOfRangeYear])
                ->assertStatus(422)
                ->assertJsonValidationErrors('career_started_year');
            $this->assertStringContainsString('경력 시작 연도', $response->json('errors.career_started_year.0'));
        }
        foreach ([now()->year, now()->year - TrainerProfile::MAX_CAREER_YEARS + 1] as $edgeYear) {
            $this->json('patch', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}", ['career_started_year' => $edgeYear])->assertStatus(200);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_트레이너_프로필을_수정할_때_보내지_않은_전문분야와_사진은_그대로_둔다()
    {
        $this->kimMinsuProfile->photoImgs()->syncMedia([UploadedFile::fake()->image('photo1.png')]);
        $url = "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}";
        $this->actingAs($this->admin, 'admin');

        $this->json('patch', $url, ['career_started_year' => 2019, 'introduction' => '관리자가 고친 소개'])->assertStatus(200)
            ->assertJsonPath('data.introduction', '관리자가 고친 소개')
            ->assertJsonPath('data.specialties', [TrainerSpecialty::REHAB])
            ->assertJsonPath('data.photo_imgs.0.name', 'photo1.png');

        $this->json('patch', $url, ['career_started_year' => 2019, 'specialties' => '', 'photo_imgs' => ''])->assertStatus(200)
            ->assertJsonPath('data.specialties', null)
            ->assertJsonPath('data.photo_imgs', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_트레이너_프로필_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/admin/trainer-profiles')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->user)->json('get', '/api/admin/trainer-profiles')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_트레이너_프로필과_자격증을_바꿀_수_없다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->actingAs($this->admin, 'admin');

        $profileUrl = "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}";
        foreach ([['trainer_id' => $leeJiwon->id], ['specialties' => TrainerSpecialty::DIET], ['career_started_year' => 1999], ['created_at' => '2020-01-01 00:00:00']] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => $profileUrl, ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '트레이너 프로필은 트레이너 프로필 수정에서 바꿔 주세요.');
        }

        $certificateUrl = "/api/admin/trainer-certificates/{$this->nsca->id}";
        foreach ([['trainer_profile_id' => $leeJiwon->trainerProfile->id], ['verified_at' => 1], ['name' => '바꾼 이름']] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => $certificateUrl, ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '자격증은 자격증 수정에서 바꿔 주세요.');
        }

        $this->kimMinsuProfile->refresh();
        $this->assertEquals([$this->kimMinsu->id, [TrainerSpecialty::REHAB], 2019], [$this->kimMinsuProfile->trainer_id, $this->kimMinsuProfile->specialties, $this->kimMinsuProfile->career_started_year]);
        $this->assertEquals([$this->kimMinsuProfile->id, null, 'NSCA-CSCS'], [$this->nsca->fresh()->trainer_profile_id, $this->nsca->fresh()->verified_at, $this->nsca->fresh()->name]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_자격증_목록을_조회할_수_있다()
    {
        $leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        TrainerCertificate::factory()->create(['trainer_profile_id' => $leeJiwon->trainerProfile->id, 'name' => 'NASM-CPT', 'issuer' => 'NASM']);

        $this->actingAs($this->admin, 'admin');

        $rows = collect($this->json('get', '/api/admin/trainer-certificates')->assertStatus(200)->assertJsonPath('meta.total', 3)->json('data'));
        $this->assertEquals('이지원', $rows[0]['trainer_profile']['trainer']['name']);

        $this->assertEqualsCanonicalizing(['NSCA-CSCS', 'NASM-CPT'], collect($this->json('get', '/api/admin/trainer-certificates', ['is_verified' => 0])->assertStatus(200)->json('data'))->pluck('name')->all());
        $this->assertEquals(['생활스포츠지도사 2급'], collect($this->json('get', '/api/admin/trainer-certificates', ['is_verified' => 1])->assertStatus(200)->json('data'))->pluck('name')->all());

        $this->json('get', '/api/admin/trainer-certificates', ['word' => '문화체육'])->assertStatus(200)->assertJsonPath('meta.total', 1);
        $this->json('get', '/api/admin/trainer-certificates', ['word' => '이지원'])->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'NASM-CPT');

        $this->json('get', '/api/admin/trainer-certificates', ['order_by' => 'acquired_year', 'order_direction' => 'asc', 'per_page' => 1])->assertStatus(200)->assertJsonCount(1, 'data');
        $this->json('get', '/api/admin/trainer-certificates', ['order_by' => 'name'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_자격증을_조회할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/trainer-certificates/{$this->nsca->id}")->assertStatus(200)
            ->assertJsonPath('data.name', 'NSCA-CSCS')
            ->assertJsonPath('data.issuer', 'NSCA')
            ->assertJsonPath('data.acquired_year', 2019)
            ->assertJsonPath('data.trainer_profile.trainer.name', '김민수');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_자격증을_인증할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/trainer-certificates/{$this->nsca->id}", [
            'name' => 'NSCA-CSCS',
            'issuer' => 'NSCA',
            'acquired_year' => 2019,
            'verified_at' => '2026-05-13 10:00:00',
        ])->assertStatus(200)->assertJsonPath('data.verified_at', '2026-05-13 10:00:00');

        $this->user->update(['center_id' => $this->gangnam->id]);
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $certificates = collect($this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}")->assertStatus(200)->json('data.trainer_profile.certificates'));
        $this->assertEquals('2026-05-13 10:00:00', $certificates->firstWhere('id', $this->nsca->id)['verified_at']);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/trainer-certificates/{$this->nsca->id}", ['name' => 'NSCA-CSCS', 'issuer' => 'NSCA', 'acquired_year' => 2019, 'verified_at' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.verified_at', null);

        $response = $this->json('patch', "/api/admin/trainer-certificates/{$this->nsca->id}", ['name' => 'NSCA-CSCS', 'issuer' => 'NSCA', 'acquired_year' => now()->year + 1, 'verified_at' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors('acquired_year');
        $this->assertStringContainsString('취득연도', $response->json('errors.acquired_year.0'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_자격증을_삭제할_수_있다()
    {
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/trainer-certificates', ['ids' => [$this->nsca->id]])->assertStatus(200);

        $this->assertFalse(TrainerCertificate::query()->whereKey($this->nsca->id)->exists());
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/trainer-profiles/{$this->kimMinsuProfile->id}")->assertStatus(200)
            ->assertJsonCount(1, 'data.certificates')
            ->assertJsonPath('data.certificates.0.name', '생활스포츠지도사 2급');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_인증_시각을_조회할_수_있다()
    {
        $rows = collect($this->actingAs($this->kimMinsu)->json('get', '/api/trainer/profile')->assertStatus(200)->json('data.trainer_profile.certificates'))->keyBy('name');

        $this->assertEquals($this->sportsInstructor->verified_at, $rows['생활스포츠지도사 2급']['verified_at']);
        $this->assertNull($rows['NSCA-CSCS']['verified_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_자격증_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('patch', "/api/admin/trainer-certificates/{$this->nsca->id}", ['name' => 'NSCA-CSCS', 'issuer' => 'NSCA', 'acquired_year' => 2019, 'verified_at' => '2026-05-13 10:00:00'])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertNull($this->nsca->fresh()->verified_at);
    }
}
