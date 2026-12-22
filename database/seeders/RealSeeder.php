<?php

namespace Database\Seeders;

use App\Enums\BodyPart;
use App\Models\Admin;
use App\Models\Exercise;
use App\Models\Holiday;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;

class RealSeeder extends Seeder
{
    /*
     * 관공서 공휴일 (관공서의 공휴일에 관한 규정). 운영을 시작하는 2026년과 다음 해.
     * 2026년 개정으로 노동절, 제헌절이 공휴일이 되고 대체공휴일도 적용된다 (정해야할것 00-18).
     * 음력 날짜(설날, 부처님오신날, 추석)는 ICU 한국 달력(dangi)으로 바꿨고, 대체공휴일은 규정 제3조로 정했다.
     * 2026, 2027년 날짜는 특일 정보 API 와 모두 같다 (2026-12-14 대조). 임시공휴일과 다음 해부터의 공휴일은 매일 도는 holidays:sync 가 등록한다
     */
    const HOLIDAYS = [
        ['date' => '2026-01-01', 'name' => '신정'],
        ['date' => '2026-02-16', 'name' => '설날 연휴'],
        ['date' => '2026-02-17', 'name' => '설날'],
        ['date' => '2026-02-18', 'name' => '설날 연휴'],
        ['date' => '2026-03-01', 'name' => '삼일절'],
        ['date' => '2026-03-02', 'name' => '대체공휴일(삼일절)'],
        ['date' => '2026-05-01', 'name' => '노동절'],
        ['date' => '2026-05-05', 'name' => '어린이날'],
        ['date' => '2026-05-24', 'name' => '부처님오신날'],
        ['date' => '2026-05-25', 'name' => '대체공휴일(부처님오신날)'],
        ['date' => '2026-06-03', 'name' => '전국동시지방선거'],
        ['date' => '2026-06-06', 'name' => '현충일'],
        ['date' => '2026-07-17', 'name' => '제헌절'],
        ['date' => '2026-08-15', 'name' => '광복절'],
        ['date' => '2026-08-17', 'name' => '대체공휴일(광복절)'],
        ['date' => '2026-09-24', 'name' => '추석 연휴'],
        ['date' => '2026-09-25', 'name' => '추석'],
        ['date' => '2026-09-26', 'name' => '추석 연휴'],
        ['date' => '2026-10-03', 'name' => '개천절'],
        ['date' => '2026-10-05', 'name' => '대체공휴일(개천절)'],
        ['date' => '2026-10-09', 'name' => '한글날'],
        ['date' => '2026-12-25', 'name' => '성탄절'],
        ['date' => '2027-01-01', 'name' => '신정'],
        ['date' => '2027-02-06', 'name' => '설날 연휴'],
        ['date' => '2027-02-07', 'name' => '설날'],
        ['date' => '2027-02-08', 'name' => '설날 연휴'],
        ['date' => '2027-02-09', 'name' => '대체공휴일(설날)'],
        ['date' => '2027-03-01', 'name' => '삼일절'],
        ['date' => '2027-05-01', 'name' => '노동절'],
        ['date' => '2027-05-03', 'name' => '대체공휴일(노동절)'],
        ['date' => '2027-05-05', 'name' => '어린이날'],
        ['date' => '2027-05-13', 'name' => '부처님오신날'],
        ['date' => '2027-06-06', 'name' => '현충일'],
        ['date' => '2027-07-17', 'name' => '제헌절'],
        ['date' => '2027-07-19', 'name' => '대체공휴일(제헌절)'],
        ['date' => '2027-08-15', 'name' => '광복절'],
        ['date' => '2027-08-16', 'name' => '대체공휴일(광복절)'],
        ['date' => '2027-09-14', 'name' => '추석 연휴'],
        ['date' => '2027-09-15', 'name' => '추석'],
        ['date' => '2027-09-16', 'name' => '추석 연휴'],
        ['date' => '2027-10-03', 'name' => '개천절'],
        ['date' => '2027-10-04', 'name' => '대체공휴일(개천절)'],
        ['date' => '2027-10-09', 'name' => '한글날'],
        ['date' => '2027-10-11', 'name' => '대체공휴일(한글날)'],
        ['date' => '2027-12-25', 'name' => '성탄절'],
        ['date' => '2027-12-27', 'name' => '대체공휴일(성탄절)'],
    ];

    /*
     * 운동 라이브러리 (전체 공용, 정해야할것 09-A). Figma 운동추가 목록 8개 순서대로, 이어서 수업일지의 루마니안 데드리프트.
     * 센터 보유 기구에는 넣지 않는다. 센터가 가입한 뒤 대표 웹 보유 기구 탭이나 트레이너앱 기구 라이브러리에서 고른다 (정해야할것 09-O).
     * 화면 예시가 모두 하체라 상체, 가슴, 등, 어깨, 코어, 유산소 운동은 운영 전에 관리자가 등록한다.
     * 다른 화면의 줄인 이름(루틴 카드 칩 스쿼트, 레그프레스 등)은 이 운동의 예시로 보고 따로 만들지 않는다
     */
    const EXERCISES = [
        ['name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER],
        ['name' => '레그 프레스 45°', 'equipment' => '레그프레스 머신', 'part' => BodyPart::LOWER],
        ['name' => '레그 컬', 'equipment' => '시티드 레그컬', 'part' => BodyPart::LOWER],
        ['name' => '레그 익스텐션', 'equipment' => '머신', 'part' => BodyPart::LOWER],
        ['name' => '덤벨 런지', 'equipment' => '덤벨 5~30kg', 'part' => BodyPart::LOWER],
        ['name' => '카프 레이즈', 'equipment' => '스미스 머신', 'part' => BodyPart::LOWER],
        ['name' => '힙 어덕션', 'equipment' => '어덕션 머신', 'part' => BodyPart::LOWER],
        ['name' => '힙 쓰러스트', 'equipment' => '바벨·스미스', 'part' => BodyPart::LOWER],
        ['name' => '루마니안 데드리프트', 'equipment' => null, 'part' => BodyPart::LOWER],
    ];

    /**
     * 실서버 최초 1회 실행용 시더.
     * 운영 환경에 반드시 필요한 기본 데이터를 생성한다.
     */
    public function run(): void
    {
        $this->createAdmin()
            ->createHolidays()
            ->createExercises();
    }

    public function createAdmin()
    {
        // 관리자 웹 로그인 계정 (POST /api/admin/login)
        Admin::factory()->create([
            'name' => '관리자',
            'email' => 'admin@naver.com',
            'password' => 'admin@naver.com',
        ]);

        return $this;
    }

    public function createHolidays()
    {
        collect(self::HOLIDAYS)->each(fn ($holiday) => Holiday::query()->firstOrCreate(['date' => $holiday['date']], $holiday));

        return $this;
    }

    // 순서는 이 배열 순서대로 1 부터다 (AutoOrder)
    public function createExercises()
    {
        collect(self::EXERCISES)->each(fn ($exercise) => Exercise::create($exercise));

        return $this;
    }

    private function attachImage(Model $model, string $collection, string $imgPath): void
    {
        $model->addMediaFile(public_path($imgPath), $collection);
    }
}
