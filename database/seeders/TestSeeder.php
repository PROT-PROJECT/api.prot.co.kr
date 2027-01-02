<?php

namespace Database\Seeders;

use App\Enums\AvailabilityRepeat;
use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Enums\Gender;
use App\Enums\InquiryType;
use App\Enums\LessonSatisfaction;
use App\Enums\LessonStatus;
use App\Enums\NoticeAudience;
use App\Enums\NoticeType;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Enums\PtPurpose;
use App\Enums\RoutineDifficulty;
use App\Enums\RoutineSetType;
use App\Enums\SatisfactionKeyword;
use App\Enums\ConversationType;
use App\Enums\MessageType;
use App\Enums\TrainerUserSource;
use App\Enums\TrainerSpecialty;
use App\Enums\UserStatus;
use App\Enums\Weekday;
use App\Enums\WithdrawReason;
use App\Enums\XpReason;
use App\Models\Availability;
use App\Models\BaseModel;
use App\Models\Block;
use App\Models\Center;
use App\Models\CenterFacility;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\CheckIn;
use App\Models\Consultation;
use App\Models\Conversation;
use App\Models\Exercise;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;
use App\Models\LessonKeyword;
use App\Models\Membership;
use App\Models\MembershipProduct;
use App\Models\Message;
use App\Models\Notice;
use App\Models\NoticeView;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Review;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\Trainer;
use App\Models\TrainerCertificate;
use App\Models\TrainerUser;
use App\Models\TrainerProfile;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutSet;
use App\Models\XpHistory;
use App\Services\MemberGrowth;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use RuntimeException;

/*
 * 테스트 전용 시더. 로컬/개발 환경에서 쓸 더미 데이터를 만든다.
 * 이름과 값은 화면 예시 그대로이고, 날짜는 시더를 돌리는 날 기준 상대 날짜다 (Figma 날짜를 박으면 개발 서버에서 이미 끝난 회원권이 된다).
 */
class TestSeeder extends Seeder
{
    // 강남점, 역삼점 체크인 비콘 UUID. 같은 UUID 를 쓰고 비콘 번호(major)로 나눈다 (정해야할것 04-G)
    const BEACON_UUID = '3765E48C-57BD-463F-B609-16AB291A874E';

    // 강남역 좌표. 센터 선택 목록의 거리(0.4km, 1.1km, 1.8km, 2.3km)가 이 점에서 나오게 경도만 옮겼다
    const GANGNAM_STATION_LATITUDE = 37.497952;
    const GANGNAM_STATION_LONGITUDE = 127.027619;

    // 강남역 위도에 둔 센터의 경도 (센터 이름 => 경도). 강남역에서 0.4km, 1.1km, 1.8km, 2.3km 다
    const NEARBY_CENTER_LONGITUDES = [
        '스트롱핏 강남점' => 127.032148,
        '바디핏 역삼' => 127.040074,
        '코어짐 선릉' => 127.048,
        'PT스튜디오 25' => 127.053661,
    ];

    // 이번달 PT 현황 (김민수): 결제 12건, 총 PT 68회 (예상 정산 6,120,000 = 68회 x 회당 90,000)
    const KIM_MINSU_MONTH_PAYMENT_COUNT = 12;
    const KIM_MINSU_MONTH_LESSON_COUNT = 68;

    // 결제 내역 표 최근 7일 건수 ("1 - 8 / 47 건")
    const RECENT_PAYMENT_COUNT = 47;

    // 결제 내역 이번달 총 매출 카드의 지난달 대비 증감률 ("+18.2% MoM")
    const SALES_CHANGE_RATE = 18.2;

    // 완료 수업이 실제로 걸린 분 (마이피티 지난 수업 "58분")
    const COMPLETED_LESSON_MINUTES = 58;

    // 설정 헬스장 정보의 처음 편의시설 (SettingsGymInfoForm initialFacilities). 이 순서로 order 1 ~ 6
    const GANGNAM_FACILITIES = ['PT룸', '샤워실', '사우나', '주차', '락커', 'GX'];

    // 세트 설정, 루틴 진행, 수업 진행 중 화면의 세트 (분류, 목표 무게 kg, 목표 횟수). 화면이 루틴의 모든 운동을 이 세트로 그린다
    const ROUTINE_SETS = [
        [RoutineSetType::WARMUP, 60, 12],
        [RoutineSetType::MAIN, 70, 10],
        [RoutineSetType::MAIN, 80, 8],
        [RoutineSetType::MAIN, 80, 6],
    ];

    // 회원 루틴확인 카드의 운동 순서 (칩 스쿼트, 레그프레스, 레그컬, 런지, 익스텐션 다음이 카프 레이즈)
    const FOCUSED_LOWER_EXERCISES = ['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션', '카프 레이즈'];

    // 루틴 진행 화면 (화요일 하체 데이). 4번째 바벨 백 스쿼트가 화면 운동이다
    const TUESDAY_LOWER_EXERCISES = ['레그 프레스 45°', '레그 컬', '레그 익스텐션', '바벨 백 스쿼트', '덤벨 런지', '카프 레이즈'];

    // 루틴 진행 화면의 바벨 백 스쿼트 세트 간 설정과 포커스 포인트 3줄 (운동별 코멘트를 줄마다 나눈다, 정해야할것 09-C)
    const SQUAT_SETTINGS = [
        'rest_seconds' => 90,
        'tempo' => '2-0-1-0 (천천히 내림)',
        'target_rpe' => 8,
        'comment' => "무릎이 발끝을 넘지 않도록 주의\n평행까지만 천천히 내려가기\n코어에 힘 주고 허리 중립 유지",
    ];

    // 루틴 진행 화면에서 이미 마친 세트 수 (앞 운동 3개 x 4세트, 바벨 백 스쿼트 SET 1, 2)
    const TUESDAY_COMPLETED_SET_COUNT = 14;

    // 트레이너 홈 오늘의 일정, 전체 일정 행 (김민수 강남점, 시각 => 회원). createPtTickets 가 만든다. Figma 22:00, 23:00 최우진 행은 21:00 행과 문구가 같다 (08)
    const KIM_MINSU_TODAY_LESSONS = ['08:00' => '박지영', '10:00' => '이수민', '14:00' => '정태호', '19:00' => '이지훈', '20:00' => '김다은', '21:00' => '최우진', '22:00' => '최우진', '23:00' => '최우진'];

    // 마이피티 지난 수업 4장(이지훈의 김민수 완료 수업, 최근 것부터)의 수업 시간(분). Figma 5월 12일 58분, 9일 62분, 7일 55분, 5일 60분 (08)
    const LEE_JIHOON_PAST_LESSON_MINUTES = [58, 62, 55, 60];

    // 회원앱 마이 숫자 칸 (이지훈, 16): "12일 연속", "총 출석 68", "총 PT 42"
    const LEE_JIHOON_CONSECUTIVE_CHECK_IN_DAYS = 12;
    const LEE_JIHOON_CHECK_IN_COUNT = 68;
    const LEE_JIHOON_COMPLETED_LESSON_COUNT = 42;

    // 이지훈의 지난 PT 이용권 담당 트레이너 (16 마이 총 PT). 지금은 퇴사해 회원앱 등록한 트레이너, 트레이너 탐색에 나오지 않는다
    const LEE_JIHOON_PAST_TRAINER = '조현우';

    /*
     * 이지훈 지난 수업 4개의 일지 (최근 수업부터, 08). [지운 루틴 이름(null 이면 하체 집중 루틴으로 시작했다), 부위, 오늘 총평, 운동 [이름 => [코멘트, 기록한 세트 [무게, 횟수]]]].
     * 5월 12일 운동 3개와 코멘트, 총평은 수업일지확인 문구 그대로이고 총 6,840 kg 이다. 9일 5,210 kg, 7일 3,420 kg 은 11 회원 상세 PT 내역 값이다.
     * 9일, 7일 부위는 회원 마이피티 제목(등과 이두, 가슴과 삼두)을 따른다 (트레이너 회원 상세 PT 내역은 같은 날을 상체, 코어로 그렸다)
     */
    const LEE_JIHOON_PAST_JOURNALS = [
        [null, BodyPart::LOWER, '오늘 전체적으로 스쿼트 폼이 많이 안정됐어요. 다음 수업엔 데드리프트 중량을 올려볼게요. 집에서 폼롤러로 햄스트링 꼭 풀어주세요! 💪', [
            '바벨 백 스쿼트' => ['척추 중립 유지가 아직 어려워요. 내려갈 때 골반이 빠지지 않게 복압을 끝까지 잡아주세요.', [[60, 12], [70, 10], [80, 8], [80, 6]]],
            '레그 프레스 45°' => ['가동범위 많이 좋아졌어요 👍 무릎이 안쪽으로 모이지 않게만 신경 써주세요.', [[60, 12], [70, 10], [80, 8], [80, 6]]],
            '루마니안 데드리프트' => ['햄스트링에 자극을 잘 느끼고 계세요. 다음 수업에는 1rm 갱신해봅시다!', [[50, 8], [60, 12], [80, 8]]],
        ]],
        ['등 집중 루틴', BodyPart::BACK, '등 운동 자세가 안정적이었어요. 랫풀다운을 당길 때 어깨가 올라가지 않게만 신경 써 주세요.', [
            '랫풀다운' => [null, [[50, 12], [55, 10], [60, 10], [65, 8]]],
            '시티드로우' => [null, [[45, 12], [50, 12], [55, 10], [60, 8]]],
            '바벨컬' => [null, [[20, 12], [25, 10], [35, 8]]],
        ]],
        ['가슴 집중 루틴', BodyPart::CHEST, '가슴 운동 첫 수업 잘 따라오셨어요. 다음 수업에는 벤치프레스 무게를 조금 올려볼게요.', [
            '벤치프레스' => [null, [[40, 12], [50, 10], [60, 8], [60, 6]]],
            '체스트프레스' => [null, [[30, 12], [40, 10], [45, 8]]],
            '딥스' => [null, [[10, 12], [10, 12], [15, 8], [15, 8]]],
        ]],
        ['하체 기초 루틴', BodyPart::LOWER, '스쿼트 깊이가 좋아졌어요. 런지를 할 때 무릎이 안쪽으로 모이지 않게 주의해 주세요.', [
            '바벨 백 스쿼트' => [null, [[50, 12], [60, 10], [70, 8]]],
            '덤벨 런지' => [null, [[10, 12], [10, 12], [12, 10]]],
            '레그 컬' => [null, [[30, 15], [35, 12], [40, 10]]],
        ]],
    ];

    // 5월 9일, 7일 일지의 운동 (08). 운동 라이브러리 RealSeeder 에 없어 TestSeeder 가 만든다 (운영 전에 관리자가 등록할 상체 운동이다)
    const UPPER_BODY_EXERCISES = [
        ['name' => '랫풀다운', 'equipment' => '랫풀다운 머신', 'part' => BodyPart::BACK],
        ['name' => '시티드로우', 'equipment' => '시티드 로우 머신', 'part' => BodyPart::BACK],
        ['name' => '바벨컬', 'equipment' => 'EZ 바', 'part' => BodyPart::BACK],
        ['name' => '벤치프레스', 'equipment' => '플랫 벤치', 'part' => BodyPart::CHEST],
        ['name' => '체스트프레스', 'equipment' => '체스트프레스 머신', 'part' => BodyPart::CHEST],
        ['name' => '딥스', 'equipment' => '딥스 스테이션', 'part' => BodyPart::CHEST],
    ];

    // 수업 진행 중 화면 "48:20". 오늘 19:00 이지훈 수업을 시작한 뒤 지난 시간(초)이다 (08)
    const IN_PROGRESS_LESSON_SECONDS = 48 * 60 + 20;

    // 수업 진행 중 화면에서 마친 세트 수 (운동 순서대로). 바벨 백 스쿼트, 레그 프레스 45° 4세트와 레그 컬 SET 1, 2 를 마쳐 지금 세트가 레그 컬 SET 3 이다 (08)
    const IN_PROGRESS_LESSON_SET_COUNTS = [4, 4, 2, 0, 0, 0];

    /*
     * 임시저장 내역 시트 문구 그대로 (08). [저장한 지 몇 초 전, 운동 이름 => 코멘트]. 19:21 (21분 전), 19:35 (7분 전), 19:42 (방금 전) 이다.
     * 오래된 것부터 만들어 자정 직후처럼 시각이 같아져도 최근 저장이 위다
     */
    const IN_PROGRESS_LESSON_DRAFTS = [
        [21 * 60, ['레그 프레스 45°' => '세트 구성 메모 저장']],
        [7 * 60, ['바벨 백 스쿼트' => '3세트까지 기록, 80kg 8회']],
        [30, ['바벨 백 스쿼트' => "척추 중립이 잘 되지 않음,\n골반이 너무 빠짐"]],
    ];

    // 정산 채우기 수업을 두는 정각 (06:00 ~ 23:00 시작, 하루 18칸)
    const SETTLEMENT_LESSON_HOURS = [6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23];

    // 일정_트레이너 Figma 가능 칸 (김민수 강남점, 매주, 예약 단위 60분). [요일, 시작, 끝]. 줄 28px 이 1시간, 6시부터다
    const KIM_MINSU_AVAILABILITIES = [
        [Weekday::MON, '08:00', '10:00'], [Weekday::MON, '13:00', '16:00'], [Weekday::TUE, '06:00', '11:00'],
        [Weekday::WED, '08:00', '12:00'], [Weekday::WED, '16:00', '20:00'], [Weekday::THU, '08:00', '12:00'],
        [Weekday::FRI, '08:00', '12:00'], [Weekday::SAT, '09:00', '14:00'],
    ];

    // 일정_트레이너 Figma 마감 칸 (김민수 강남점, 60분). [요일, 시작, 회원]
    const KIM_MINSU_WEEK_LESSONS = [
        [Weekday::MON, '09:00', '지은경'], [Weekday::MON, '13:00', '이승재'], [Weekday::TUE, '17:00', '정인범'], [Weekday::FRI, '15:00', '우돌석'],
    ];

    // 시간표보기_회원 Figma 가능 칸 (이지원 강남점, 매주, 예약 단위 60분). 줄 26px 이 1시간, 7시부터다
    const LEE_JIWON_AVAILABILITIES = [
        [Weekday::MON, '09:00', '12:00'], [Weekday::MON, '14:00', '18:00'], [Weekday::TUE, '08:00', '13:00'], [Weekday::TUE, '18:00', '21:00'],
        [Weekday::WED, '09:00', '12:00'], [Weekday::WED, '19:00', '22:00'], [Weekday::THU, '07:00', '12:00'], [Weekday::FRI, '09:00', '12:00'],
        [Weekday::FRI, '15:00', '21:00'], [Weekday::SAT, '10:00', '14:00'],
    ];

    // 시간표보기_회원 Figma 마감 칸 (이지원 강남점, 60분). 화요일은 가능 칸이 모두 마감이다. 목 11:00 은 이지훈 무료 체험 수업이다
    const LEE_JIWON_WEEK_LESSONS = [
        [Weekday::MON, '10:00'], [Weekday::MON, '15:00'], [Weekday::WED, '11:00'], [Weekday::THU, '08:00'], [Weekday::FRI, '16:00'],
        [Weekday::TUE, '08:00'], [Weekday::TUE, '09:00'], [Weekday::TUE, '10:00'], [Weekday::TUE, '11:00'], [Weekday::TUE, '12:00'],
        [Weekday::TUE, '18:00'], [Weekday::TUE, '19:00'], [Weekday::TUE, '20:00'],
    ];

    // 트레이너 전체 탐색, 검색 결과, 프로필의 년차 (06). 시작한 해는 시더를 돌린 해 기준으로 넣는다
    const TRAINER_CAREER_YEARS = ['김민수' => 8, '이지원' => 5, '박민수' => 3, '최서연' => 6, '도현' => 4, '김다은' => 3, '김태성' => 10, '김지원' => 5];

    // 트레이너가 받은 리뷰 수 (트레이너 카드 "리뷰 N", 리뷰 관리 받은 후기). 나만 보기는 김민수의 2개뿐이다
    const TRAINER_REVIEW_COUNTS = ['김민수' => 128, '이지원' => 96, '박민수' => 120, '최서연' => 150, '도현' => 110];

    // 리뷰 관리 요약 (김민수). 분류 탭 문구의 개수(답글 대기 2, 답글 완료 120, 나만보기 1)는 요약 카드와 맞지 않아 요약 카드를 따른다
    const KIM_MINSU_REVIEW_SUMMARY = ['total' => 128, 'waiting_count' => 10, 'replied_count' => 118, 'private_count' => 2, 'reply_rate' => 92];

    const KIM_MINSU_KEYWORD_COUNTS = [
        SatisfactionKeyword::POSTURE_CARE => 6,
        SatisfactionKeyword::KIND => 5,
        SatisfactionKeyword::PROFESSIONAL => 4,
        SatisfactionKeyword::FITS_MY_LEVEL => 2,
        SatisfactionKeyword::CLEAR_EXPLANATION => 1,
    ];

    // 화면 문구 리뷰 (06). 김민수가 받았다
    const LEE_DOYOON_REVIEW = '무릎 통증 때문에 운동을 거의 못하다가 민코치님 만나서 정말 좋아졌어요. 매번 자세 꼼꼼히 봐주시고 통증 부위 케어해주셔서 감사합니다 !';
    const LEE_JIHOON_RECENT_REVIEW = '11회차 진행 중, 무릎 통증 없이 스쿼트 70kg 달성!';
    const LEE_JIHOON_REPLIED_REVIEW = '무릎 통증 잡아주시면서 스쿼트 자세를 교정해주셨어요. 디테일한 코칭 최고입니다.';
    const LEE_JIHOON_REVIEW_REPLY = '지훈님 꾸준함 덕분이에요! 다음엔 90kg 가봅시다 💪';
    const PARK_MINJI_REVIEW = '친절하고 자세 교정 꼼꼼하게 봐주세요. 추천!';
    const PARK_JIYOUNG_PRIVATE_REVIEW = '수업은 좋은데 시간을 자주 변경하셔서 일정 맞추기 어려웠어요.';

    const LEE_DOYOON_REVIEW_KEYWORDS = [SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE];
    const LEE_JIHOON_RECENT_REVIEW_KEYWORDS = [SatisfactionKeyword::FITS_MY_LEVEL];
    const LEE_JIHOON_REPLIED_REVIEW_KEYWORDS = [SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::POSTURE_CARE];
    const PARK_MINJI_REVIEW_KEYWORDS = [SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE];

    const REVIEW_LESSON_USERS = [
        '김민수' => ['이도윤', '유다인', '김재현', '임수아', '노수민'],
        '이지원' => ['유다인', '김재현', '이수민', '한지원'],
        '박민수' => ['김재현', '한지원', '박서연', '서나래'],
        '최서연' => ['이도윤', '유다인', '박서연', '임수아', '서나래'],
        '도현' => ['이수민', '노수민', '한지원', '이도윤', '김재현'],
    ];

    const REVIEW_LESSON_KEYWORDS = [
        '김민수' => [
            '이도윤' => [SatisfactionKeyword::KIND, SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::FITS_MY_LEVEL],
            '유다인' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::POSTURE_CARE],
            '김재현' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::POSTURE_CARE],
            '임수아' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::POSTURE_CARE],
            '노수민' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::POSTURE_CARE],
        ],
        '이지원' => [
            '유다인' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '김재현' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '이수민' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION],
            '한지원' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL],
        ],
        '박민수' => [
            '김재현' => [SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::POSTURE_CARE],
            '한지원' => [SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::POSTURE_CARE],
            '박서연' => [SatisfactionKeyword::PROFESSIONAL, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::POSTURE_CARE],
            '서나래' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL],
        ],
        '최서연' => [
            '이도윤' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '유다인' => [SatisfactionKeyword::KIND, SatisfactionKeyword::FITS_MY_LEVEL],
            '박서연' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '임수아' => [SatisfactionKeyword::KIND, SatisfactionKeyword::FITS_MY_LEVEL],
            '서나래' => [SatisfactionKeyword::KIND, SatisfactionKeyword::PROFESSIONAL],
        ],
        '도현' => [
            '이수민' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '노수민' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '한지원' => [SatisfactionKeyword::KIND, SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '이도윤' => [SatisfactionKeyword::CLEAR_EXPLANATION, SatisfactionKeyword::FITS_MY_LEVEL],
            '김재현' => [SatisfactionKeyword::POSTURE_CARE, SatisfactionKeyword::FITS_MY_LEVEL],
        ],
    ];

    const SATISFACTION_NEW_COUNT = 2;

    // 리뷰를 채울 완료 수업을 두는 정각 (09:00 ~ 18:00 시작)
    const REVIEW_LESSON_HOURS = [18, 17, 16, 15, 14, 13, 12, 11, 10, 9];

    /*
     * 이지훈과 김민수 대화의 오늘 메시지 (트레이너 대화 상세 순서와 시각). [보낸 사람(User::class 이지훈, Trainer::class 김민수), 보낸 시각, 종류, 글, 상대가 읽은 시각].
     * 이지훈 쪽 읽지 않은 수는 2 (14:10, 14:14) 이고 김민수 쪽은 모두 읽었다. 14:10 은 PT 수업 종료 카드다 (Figma 메시지 · 수업 종료 860:21314 의 [만족도 응답])
     */
    const LEE_JIHOON_TODAY_MESSAGES = [
        [User::class, '14:01', MessageType::TEXT, '오늘 수업 너무 좋았어요! 감사합니다 🙏', '14:05'],
        [Trainer::class, '14:05', MessageType::TEXT, '고생하셨어요 지훈님! 폼 많이 좋아졌어요 💪', '14:08'],
        [Trainer::class, '14:06', MessageType::TEXT, '다음 수업 때 폼롤러 가져올게요!', '14:08'],
        [Trainer::class, '14:10', MessageType::LESSON_ENDED, null, null],
        [Trainer::class, '14:14', MessageType::TEXT, '다음 수업 때 뵙겠습니다!', null],
    ];

    /*
     * 대표 회원 메시지 패널 5건 (Figma 2026.05.20 을 오늘로 본다). [보낸 사람(User::class 박서연, Owner::class 박지훈), 보낸 시각, 글, 상대가 읽은 시각].
     * 대표는 읽음 API 가 없어 회원이 보낸 메시지는 읽지 않은 채다
     */
    const PARK_SEOYEON_OWNER_MESSAGES = [
        [User::class, '14:14', '안녕하세요! PT 4회권을 12회권으로 업그레이드 가능한가요?', null],
        [Owner::class, '14:21', '안녕하세요 박서연님! 네, 차액만 결제하시면 바로 전환 가능합니다 😊', '14:25'],
        [User::class, '14:25', "오 좋네요.\n차액이 얼마나 될까요?", null],
        [Owner::class, '14:30', '현재 4회권 잔여 2회 기준으로 12회권 전환 시 1,020,000원입니다. 결제 도와드릴까요?', '14:33'],
        [User::class, '14:33', "네 그럼 이번 주말에 방문해서\n결제할게요!", null],
    ];

    // 회원 대화 목록 최서연 트레이너 행, 트레이너 대화 목록 정태호 행의 마지막 메시지 (어제)
    const CHOI_SEOYEON_REPLY = '네 그때 뵙겠습니다 😊';
    const JUNG_TAEHO_MESSAGE = '첫 PT였는데 재밌어요. 감사합니다 😊';

    /*
     * 대표 대시보드 상담 카드 5행이자 회원 상담 신청 내역 목록 첫 5행 (최신순, 05). [회원, 요청 사항, 방문 목적, 상태, 방문 날(오늘부터 며칠 뒤), 방문 시각].
     * 신청 시각은 getConsultationDashboardCreatedAts 다. Figma 목록 행은 모두 회원권등록이지만 분류 탭 건수(회원권등록 4, PT 등록 8)를 따른다
     */
    const CONSULTATION_DASHBOARD_ROWS = [
        ['김민지', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.', ConsultationPurpose::PT, ConsultationStatus::PENDING, 1, '11:00'],
        ['이도윤', '혹시 PT 상담은 어떻게 하면 되나요?', ConsultationPurpose::PT, ConsultationStatus::PENDING, 1, '14:00'],
        ['박서연', 'PT 4회권을 12회권으로 업그레이드 가능한가요?', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 2, '15:00'],
        ['정태우', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 2, '17:00'],
        ['최유진', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 3, '12:00'],
    ];

    // 회원 상담 신청 내역 캘린더 Figma 칸 "정태우 / 회원권등록" (이번 주 요일, 방문 시각, 요청 사항). 목요일 칸은 상담 신청 확인 패널의 요청사항이다
    const JUNG_TAEWOO_CALENDAR_VISITS = [
        [Weekday::MON, '08:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::MON, '11:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::MON, '14:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::THU, '10:00', '동네 할인 되나요?'],
    ];

    // 최유진의 반려된 상담 (내일 이 시각). 회원앱에서 이 시는 다시 고를 수 있다
    const REJECTED_CONSULTATION_TIME = '16:00';

    /*
     * 회원 이지훈 문의내역 3건 (최신순, 14). [유형, 제목, 내용, 접수 날(며칠 전), 접수 시각, 익명 여부, 답변, 답변 날(며칠 전), 답변 시각].
     * 대표 웹 대시보드의 05.20 을 오늘로 보고 Figma 날짜(5월 12일 답변 5월 13일, 5월 8일, 4월 30일 답변 5월 2일)를 옮겼다. 시각은 화면에 없어 정했다
     */
    const LEE_JIHOON_INQUIRIES = [
        [InquiryType::FACILITY, '3층 러닝머신 5번 소음이 심해요', '벨트 쪽에서 큰 소음이 나요. 점검 부탁드립니다.', 8, '21:10', 0, '안녕하세요 지훈님! 5번 러닝머신은 5/13 오전 점검 완료했습니다. 불편 드려 죄송합니다 🙏', 7, '11:20'],
        [InquiryType::SUGGESTION, '아침 GX 시간대 추가 건의', '오전 7시 스피닝 클래스가 있으면 좋겠어요.', 12, '07:40', 1, null, null, null],
        [InquiryType::HYGIENE, '샤워실 수압 문의', '남자 샤워실 끝자리 수압이 약해요.', 20, '22:15', 0, '배관 점검 후 정상화되었습니다. 알려주셔서 감사합니다!', 18, '14:00'],
    ];

    // 강남점 대표 문의 패널 5행이자 대시보드 문의 카드 행 (최신순, 모두 미응답, 14). [회원, 유형, 제목, 내용]. 접수 시각은 getInquiryPanelCreatedAts 다. 본문 예시가 없는 행은 제목과 같은 글이다
    const INQUIRY_PANEL_ROWS = [
        ['김민지', InquiryType::HYGIENE, '5층 샤워실 온수가 미지근해요', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.'],
        ['이도윤', InquiryType::SUGGESTION, '주말 새벽 6시 오픈 운영을 검토해주세요', '주말 새벽 6시 오픈 운영을 검토해주세요'],
        ['박서연', InquiryType::MEMBERSHIP, 'PT 4회권을 12회권으로 업그레이드 가능한가요?', 'PT 4회권을 12회권으로 업그레이드 가능한가요?'],
        ['정태우', InquiryType::FACILITY, '러닝머신 7번이 매번 멈춰요', '7번 러닝머신이 10분쯤 뛰면 갑자기 속도가 0으로 떨어지면서 멈춰요. 벌써 세 번째예요. 위험할 뻔했습니다. 점검 부탁드립니다.'],
        ['최유진', InquiryType::SUGGESTION, '락커룸 자물쇠가 너무 작아요', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.'],
    ];

    // 대표 문의 상세의 첨부 사진이 있는 문의 (패널 정태우 행). Figma 는 회색 자리만 그려 아무 이미지를 넣는다
    const INQUIRY_PHOTO_USER = '정태우';

    // 헬스장변경 시트 최근 이용 헬스장의 이지훈 명부 행 (센터 => 가입한 지 며칠 전). 강남점(260일 전)보다 먼저 가입했고 시트는 가입이 최근인 센터부터다 (14)
    const LEE_JIHOON_PAST_CENTERS = ['바디핏 역삼' => 300, '코어짐 선릉' => 450, 'PT스튜디오 25' => 600];

    // 대표 회원 관리 표 행의 이메일 (11 UserBoard). 송예진은 아래 연동필요 행에 넣는다
    const OWNER_BOARD_EMAILS = [
        '박서연' => 'seoyeon@gmail.com', '정태우' => 'taewoo@naver.com', '한지원' => 'jiwon@kakao.com', '임수아' => 'sua@hotmail.com',
        '조현우' => 'hyunwoo@daum.net', '김재현' => 'jaehyun@gmail.com', '노수민' => 'sumin@gmail.com', '유다인' => 'dain@kakao.com',
    ];

    // 대표 트레이너 관리 숫자 카드 "+1 이번달" 의 이번 달 입사 트레이너 (11). 강남점 수업, 회원 연결이 없는 트레이너다
    const THIS_MONTH_JOINED_TRAINER = '김지원';

    const LEE_JIHOON_COACHING_MEMO = "• 무릎 인대 약함: 와이드, 풀스쿼트 주의\n• 단백질 1.6g/kg 목표\n• 6월 목표: 백스쿼트 90kg 5회";

    // 대표 공지 이벤트01 표 7행의 제목과 조회수 (최신순 화면 행 순서, 13). 숫자 카드 "47건", "31건", "3건", "8,420" 은 표 행과 맞지 않는 Figma 값이라 맞추지 않는다
    const NOTICE_BOARD_VIEW_COUNTS = [
        '5월 시설 정기점검 안내 (러닝머신 교체)' => 842,
        '여름맞이 PT 10회 등록 시 2회 추가 증정 🎁' => 1530,
        '샤워실 온수 공급 시간 변경 안내' => 421,
        '친구 추천 이벤트: 추천인, 신규회원 모두 1개월 무료' => 0,
        '주차장 만차 시 인근 공영주차장 이용 안내' => 288,
        '4월 출석왕 이벤트 결과 발표' => 967,
        '개인정보 처리방침 개정 안내' => 0,
    ];

    // 게시글화면 "5월 휴무 안내 (어린이날)" 본문 세 문단 (13). 에디터가 만드는 HTML 로 넣는다
    const MAY_HOLIDAY_DESCRIPTION = '<p>안녕하세요, 스트롱핏 강남점입니다.</p>'
        . '<p>5월 5일 어린이날은 정상 휴무입니다. 5월 6일 대체공휴일은 06:00 ~ 18:00 단축 운영하며, GX 수업은 휴강됩니다.</p>'
        . '<p>PT 예약은 트레이너별 일정을 확인 후 진행해 주세요. 이용에 참고 부탁드립니다.</p>';

    // 조회 기록과 조회수용 회원 계정을 한 번에 넣는 행 수 (13)
    const INSERT_CHUNK_SIZE = 500;

    /*
     * 대표 대시보드 KPI 카드 (03). 처음 기간(이번달 1일 ~ 오늘)의 이번 값과 비교 값(시작일, 끝일을 한 달 앞으로 옮긴 기간과 비교 날)이다.
     *   앱 이용중 회원 "312명", "+9 명": 오늘 23:59:59 와 비교 날 23:59:59 에 앱과 이어져 있던 강남점 명부 행
     *   PT 등록 건수 "186 건": Figma "+12.4%" 가 정확히 나오는 정수가 없어 가장 가까운 165건(+12.7%)과 견준다
     *   일일 앱 출석 회원수: Figma "1,525 명" 은 앱 이용중 회원보다 많아 만들 수 없어 증감률 "+20.1%" 만 맞춘다
     *   응답 대기 요청 "-3 건": 지금 값은 14 시더의 미응답 6건이다 (Figma 12 건). 비교 날에 미응답이던 답변한 문의로 증감을 맞춘다
     */
    const DASHBOARD_APP_USER_COUNT = 312;
    const DASHBOARD_PREVIOUS_APP_USER_COUNT = 303;
    const DASHBOARD_PT_TICKET_COUNT = 186;
    const DASHBOARD_PREVIOUS_PT_TICKET_COUNT = 165;
    const DASHBOARD_CHECK_IN_COUNT = 161;
    const DASHBOARD_PREVIOUS_CHECK_IN_COUNT = 134;
    const DASHBOARD_PENDING_INQUIRY_CHANGE = -3;

    /*
     * 대표 회원 관리 상태 탭의 Figma 인원 (11 UserBoard "만료 임박 18", "만료 12", "휴먼 24"). 화면 예시 회원이 채우지 못한 만큼 대시보드 앱 회원으로 채운다.
     * "이용중 186" 은 탭 합(240)이 전체 회원 수와 맞지 않는 Figma 값이라 맞추지 않고 나머지 회원이 모두 이용중이다
     */
    const OWNER_BOARD_STATUS_COUNTS = [UserStatus::EXPIRING => 18, UserStatus::EXPIRED => 12, UserStatus::DORMANT => 24];

    // 대시보드 KPI 를 채우는 강남점 앱 회원의 이름 앞부분과 담당 트레이너 (03). 이용권 담당은 대시보드 트레이너별 일정의 트레이너를 차례로 고른다
    const APP_USER_NAME_PREFIX = '앱 이용 회원';
    const APP_USER_TRAINERS = ['이서연', '최유리', '정도윤', '박정호'];

    /*
     * 대시보드 오늘의 트레이너별 일정 카드 행 (03, 트레이너 => 오늘 수업 시작 시각). Figma 행 시각 그대로이고 회원은 KPI 를 채우는 앱 회원이다.
     * 김민수 행은 08 시더의 오늘 8건이고, 정도윤과 박정호는 08, 10 시더의 오늘 수업(문지호 17:00, 결제 내역 1회 PT)이 더해진다
     */
    const DASHBOARD_TRAINER_LESSONS = [
        '이서연' => ['10:00', '14:00', '17:00'],
        '박정호' => ['14:00', '17:00', '20:00'],
        '최유리' => ['18:00', '21:00'],
        '정도윤' => ['08:00', '11:00'],
    ];

    // 대시보드 트레이너별 일정에서 빠지는 것 확인용 (03): 최유리 오늘 취소 수업과 이서연 어제 수업의 시각
    const DASHBOARD_CANCELED_LESSON_TIME = '15:00';
    const DASHBOARD_YESTERDAY_LESSON_TIME = '11:00';

    /*
     * 대시보드 방금 작성된 수업 일지 카드 4행 (03, 최근 작성부터). [트레이너, 회원, 부위, 작성한 지 몇 분 전, 총평, 운동 기록 [운동 이름 => 기록한 세트 [무게, 횟수]]].
     * 칩 두 번째 값(스쿼트, 등, 안정성, 재활)은 정해야할것 03-D 대로 운동 기록 첫 행의 운동 이름에 화면 값을 그대로 넣었다 (DASHBOARD_JOURNAL_EXERCISES)
     */
    const DASHBOARD_JOURNALS = [
        ['김민수', '박서연', BodyPart::LOWER, 12, '오늘 60kg 8회 4세트. 폼 안정. 다음주 65kg 도전 예정.', ['스쿼트' => [[60, 8], [60, 8], [60, 8], [60, 8]], '레그 프레스 45°' => [[100, 12], [100, 12], [100, 12]]]],
        ['이서연', '정태우', BodyPart::UPPER, 60, '풀업 보조 없이 5회 성공! 어깨 컨디션 양호.', ['등' => [[0, 5], [0, 5], [0, 5]], '랫풀다운' => [[40, 12], [40, 12], [40, 12]]]],
        ['박정호', '임수아', BodyPart::CORE, 120, '플랭크 자세 좋아짐. 손목 통증으로 푸시업 대체 진행.', ['안정성' => [[0, 12], [0, 12], [0, 12]]]],
        ['김민수', '한지원', BodyPart::LOWER, 180, '무릎 부담 줄이는 폼으로 변경. 통증 8에서 3으로 호전.', ['재활' => [[20, 15], [20, 15], [20, 15]], '레그 익스텐션' => [[25, 12], [25, 12]]]],
    ];

    /*
     * 수업 일지 카드 칩 두 번째 값을 그리는 운동 (03-D 가 정해질 때까지 화면 값). 운동 라이브러리(운동추가)에 보이지 않게 관리자가 지운 운동으로 두고
     * 일지는 지운 운동도 이름이 보인다 (LessonJournalExercise 의 exercise 관계가 withTrashed 다)
     */
    const DASHBOARD_JOURNAL_EXERCISES = ['스쿼트' => BodyPart::LOWER, '등' => BodyPart::BACK, '안정성' => BodyPart::CORE, '재활' => BodyPart::LOWER];

    /*
     * 대시보드 응답 대기 요청 지난달 대비 "-3 건" 을 맞추는 강남점 문의 (03). 비교 날 23:59:59 에 미응답이었고 그 뒤 답변해 지금은 미응답이 아니다.
     * [회원, 유형, 제목, 내용, 접수 날(며칠 전), 답변, 답변 날(며칠 전)]. 접수는 비교 날(28 ~ 31일 전)보다 앞이고 답변은 그 뒤다.
     * 14 시더의 미응답 6건은 모두 비교 날 뒤에 접수해 지난달 미응답은 이 9건이다 (지금 6, 비교 날 9 라 -3)
     */
    const DASHBOARD_ANSWERED_INQUIRIES = [
        ['박지영', InquiryType::FACILITY, '샤워실 드라이기가 고장났어요', '여자 샤워실 두 번째 드라이기가 켜지지 않아요.', 40, '새 드라이기로 교체했습니다. 불편을 드려 죄송합니다.', 26],
        ['이도윤', InquiryType::MEMBERSHIP, '회원권 일시정지 가능한가요?', '출장으로 2주 정도 나오지 못할 것 같아요. 일시정지가 되나요?', 39, '프런트에서 최대 30일까지 일시정지를 신청하실 수 있어요.', 25],
        ['유다인', InquiryType::SUGGESTION, '토요일 오전 요가 수업을 열어주세요', '주말 오전에 들을 수 있는 GX 수업이 있으면 좋겠어요.', 38, '다음 달부터 토요일 오전 10시 요가 클래스를 엽니다.', 24],
        ['박서연', InquiryType::MEMBERSHIP, 'PT 이용권 기간 연장 문의', '부상으로 한 달 쉬었는데 PT 이용권 기간을 늘릴 수 있을까요?', 37, '진단서를 프런트에 보여 주시면 쉰 기간만큼 연장해 드려요.', 22],
        ['한지원', InquiryType::HYGIENE, '탈의실 바닥이 미끄러워요', '샤워실 앞 탈의실 바닥에 물기가 많아 미끄러워요.', 36, '미끄럼 방지 매트를 깔고 청소 횟수를 늘렸습니다.', 20],
        ['임수아', InquiryType::FACILITY, '케이블 머신 손잡이가 헐거워요', '2층 케이블 머신 왼쪽 손잡이가 흔들려요.', 35, '손잡이 부품을 교체했습니다. 알려주셔서 감사합니다.', 18],
        ['노수민', InquiryType::SUGGESTION, '주차 할인 시간을 늘려주세요', 'PT 받고 샤워까지 하면 2시간이 넘어요. 3시간까지 할인되면 좋겠어요.', 34, '건물 관리사무소와 협의해 이번 달부터 3시간까지 할인됩니다.', 15],
        ['서나래', InquiryType::MEMBERSHIP, '회원권 양도 문의', '이사를 가게 되어 남은 회원권을 가족에게 넘기고 싶어요.', 33, '가족 양도는 프런트에서 신분증 확인 후 바로 처리해 드려요.', 12],
        ['이수민', InquiryType::FACILITY, '3층 에어컨이 너무 세요', '3층 유산소 구역 에어컨 바람이 너무 차가워요.', 32, '3층 냉방 온도를 2도 올렸습니다.', 10],
    ];

    // 트레이너 홈 문의 카드 "1 응답" 을 채우는 김민수 대화의 읽지 않은 메시지 (12, 03). 회원 이수민이 그제 보냈다 [보낸 시각, 글]
    const LEE_SUMIN_UNREAD_MESSAGES = [
        ['20:00', '오늘 수업 끝나고 식단 질문 드려도 될까요?'],
        ['20:02', '저녁에 탄수화물을 얼마나 먹어야 할지 궁금해요.'],
    ];

    private array $centers = [];

    private array $trainers = [];

    // 강남점 명부 행 (이름 => CenterUser)
    private array $centerUsers = [];

    private array $ptProducts = [];

    // 이지훈 루틴 (이름 => Routine). 김민수의 하체 집중 루틴 3개는 이름 뒤에 난이도를 붙여 나눈다
    private array $routines = [];

    // 15 알림 시더의 공지 알림이 가리키는 강남점 글 (제목 => Notice, 13)
    private array $notices = [];

    // 이지훈과 김민수 대화. 수업일지 도착 알림(createNotifications)이 가리키고 메시지(createConversations)를 담는다
    private ?Conversation $kimMinsuConversation = null;

    // 수업일지 도착 알림과 메시지 카드가 가리키는 이지훈 일지와 보낸 시각 (createNotifications 가 고른다)
    private ?LessonJournal $leeJihoonArrivedJournal = null;

    private ?Carbon $leeJihoonJournalArrivedAt = null;

    private int $contactSequence = 0;

    // 비교 날 앞에 이어진 대시보드 앱 회원의 명부 행 id (03, 만든 순서). 이용권과 출석을 앞에서부터 차례로 넣는다
    private array $appUserIds = [];

    // 비교 날 뒤에 이어진 대시보드 앱 회원의 명부 행 id (03)
    private array $laterAppUserIds = [];

    // 이용권을 넣은 앱 회원 수 (appUserIds 의 다음 차례)
    private int $appUserTicketCount = 0;

    // 앱 회원 명부 행 id => 담당 트레이너 id (이용권 담당. 한 회원은 한 트레이너와 이어진다)
    private array $appUserTrainerIds = [];

    private array $reviewSatisfactions = [];

    public function run(): void
    {
        /*
         * 알림은 08 수업일지(도착 알림이 가리키는 일지, 미작성 알림이 고르는 쓰지 않은 수업)와 13 공지(공지 알림이 가리키는 글) 뒤에 만든다.
         * 03 대시보드 이용권, 출석, 문의는 다른 단계가 만든 수를 세고 모자란 만큼 더해 마지막에 만든다
         */
        $this->createCenters()
            ->createTrainers()
            ->createUsers()
            ->createAppUsers()
            ->createProducts()
            ->createMemberships()
            ->createKimMinsuWeekLessons()
            ->createPtTickets()
            ->createDashboardTrainerLessons()
            ->createPayments()
            ->createSettlement()
            ->createRecentPayments()
            ->createCheckIns()
            ->createRoutines()
            ->createWorkouts()
            ->createAvailabilities()
            ->createPtBookings()
            ->createConsultations()
            ->createInquiries()
            ->createLessonJournals()
            ->createDashboardJournals()
            ->createCenterExercises()
            ->createNotices()
            ->createNotifications()
            ->createTrainerProfiles()
            ->createReviews()
            ->createSatisfactions()
            ->createConversations()
            ->createLeeJihoonPastPtTicket()
            ->alignTrainerUserLinkedAt()
            ->createCoachingMemos()
            ->createDashboardKpis()
            ->refreshMemberGrowths();
    }

    // 회원 성장(누적 XP, 출석일)을 출석 기록에서 다시 세어 회원 행에 남긴다 (칭호를 얻은 회원 수). 출석을 만드는 단계가 모두 끝난 뒤에 센다
    public function refreshMemberGrowths()
    {
        User::withTrashed()
            ->whereHas('centerUsers', fn ($centerUserQuery) => $centerUserQuery->withTrashed()->has('checkIns'))
            ->get()
            ->each(function (User $user) {
                $this->createXpHistories($user);
                $user->refreshGrowth();
            });

        return $this;
    }

    private function createXpHistories(User $user): void
    {
        $firstCheckIns = CheckIn::query()
            ->whereIn('center_user_id', CenterUser::withTrashed()->where('user_id', $user->id)->select('id'))
            ->orderBy('checked_in_at')
            ->orderBy('id')
            ->get()
            ->unique(fn (CheckIn $checkIn) => Carbon::parse($checkIn->checked_in_on)->toDateString())
            ->values();
        $dates = $firstCheckIns->map(fn (CheckIn $checkIn) => Carbon::parse($checkIn->checked_in_on)->toDateString());
        $rewardedDates = XpHistory::query()->where('user_id', $user->id)->where('reason', XpReason::CHECK_IN)->pluck('earned_on')
            ->map(fn ($earnedOn) => Carbon::parse($earnedOn)->toDateString())
            ->all();
        $unrewardedCheckIns = $firstCheckIns->reject(fn (CheckIn $checkIn) => in_array(Carbon::parse($checkIn->checked_in_on)->toDateString(), $rewardedDates, true));

        MemberGrowth::getRewardRows($user->id, $unrewardedCheckIns, $dates)
            ->chunk(500)
            ->each(fn (Collection $chunk) => XpHistory::query()->insert($chunk->values()->all()));
    }

    public function createCenters()
    {
        $owner = Owner::factory()->create([
            'name' => '박지훈',
            'contact' => '01023456789',
            'email' => 'owner@naver.com',
            'password' => 'owner@naver.com',
        ]);

        $this->centers['강남점'] = Center::factory()->create([
            'owner_id' => $owner->id,
            'name' => '스트롱핏 강남점',
            'code' => 'KS482',
            'business_number' => '1234567890',
            'contact' => '0212345678',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'introduction' => '강남역 3번 출구 도보 2분. 최신 머신과 1:1 맞춤 PT, 그룹 GX를 운영하는 프리미엄 피트니스입니다.',
            'beacon_uuid' => self::BEACON_UUID,
            'beacon_major' => 1,
            'latitude' => self::GANGNAM_STATION_LATITUDE,
            'longitude' => self::NEARBY_CENTER_LONGITUDES['스트롱핏 강남점'],
        ]);

        // 강남점 편의시설. 역삼점은 편의시설이 없는 센터로 둔다
        foreach (self::GANGNAM_FACILITIES as $index => $facility) {
            CenterFacility::factory()->create(['center_id' => $this->centers['강남점']->id, 'name' => $facility, 'order' => $index + 1]);
        }

        // 헬스장 바꾸기 메뉴 예시. 좌표가 없는 센터라 센터 목록에서 거리 없이 맨 뒤에 온다
        $this->centers['역삼점'] = Center::factory()->create([
            'owner_id' => $owner->id,
            'name' => '스트롱핏 역삼점',
            'business_number' => '1234567891',
            'beacon_uuid' => self::BEACON_UUID,
            'beacon_major' => 2,
            'latitude' => null,
            'longitude' => null,
        ]);

        $owner->update(['center_id' => $this->centers['강남점']->id]);

        // 트레이너 근무 센터 예시 (다른 대표)
        $this->centers['짐무드 선릉점'] = $this->createOtherOwnerCenter('짐무드 선릉점', null);

        // 센터 선택 목록 카드 예시 (CenterSelectForm). 14 문의 헬스장변경 시트의 최근 이용 헬스장이기도 하다 (createInquiries)
        $this->centers['바디핏 역삼'] = $this->createOtherOwnerCenter('바디핏 역삼', self::NEARBY_CENTER_LONGITUDES['바디핏 역삼']);
        $this->centers['코어짐 선릉'] = $this->createOtherOwnerCenter('코어짐 선릉', self::NEARBY_CENTER_LONGITUDES['코어짐 선릉']);
        $this->centers['PT스튜디오 25'] = $this->createOtherOwnerCenter('PT스튜디오 25', self::NEARBY_CENTER_LONGITUDES['PT스튜디오 25'], 'D5520');

        return $this;
    }

    public function createTrainers()
    {
        $gangnam = $this->centers['강남점'];

        // 근무 센터 2곳 예시. 지금 센터는 강남점이다
        $this->trainers['김민수'] = $this->createTrainer('김민수', Gender::MALE, 'MS941');
        $this->addCenterTrainer('김민수', $gangnam, CenterTrainerStatus::ACTIVE, today()->subYears(2));
        $this->addCenterTrainer('김민수', $this->centers['짐무드 선릉점'], CenterTrainerStatus::ACTIVE, today()->subYear());

        foreach (['박정호' => Gender::MALE, '이지원' => Gender::FEMALE, '김재현' => Gender::MALE] as $name => $gender) {
            $this->trainers[$name] = $this->createTrainer($name, $gender);
            $this->addCenterTrainer($name, $gangnam, CenterTrainerStatus::ACTIVE, today()->subYear());
        }

        $this->trainers['노수민'] = $this->createTrainer('노수민', Gender::FEMALE);
        $this->addCenterTrainer('노수민', $gangnam, CenterTrainerStatus::ON_LEAVE, today()->subYear());

        // 트레이너 관리 퇴사 뱃지 예시. 아래 지금 센터 다시 정하기로 지금 센터가 비워진다
        $this->trainers['조현우'] = $this->createTrainer('조현우', Gender::MALE);
        $this->addCenterTrainer('조현우', $gangnam, CenterTrainerStatus::RESIGNED, today()->subYears(2));

        // 묶음 파일이 더한 화면 예시 트레이너 (대시보드, 결제, 리뷰, 메시지)
        $trainers = [
            '정도윤' => Gender::MALE, '이서연' => Gender::FEMALE, '최유리' => Gender::FEMALE, '박서연' => Gender::FEMALE,
            '최서연' => Gender::FEMALE, '장인범' => Gender::MALE, '박민수' => Gender::MALE, '도현' => Gender::MALE,
            '김다은' => Gender::FEMALE, '김태성' => Gender::MALE, '김지원' => Gender::FEMALE,
        ];

        foreach ($trainers as $name => $gender) {
            $this->trainers[$name] = $this->createTrainer($name, $gender);
            $joinedOn = $name === self::THIS_MONTH_JOINED_TRAINER ? today()->startOfMonth() : today()->subMonths(6);
            $this->addCenterTrainer($name, $gangnam, CenterTrainerStatus::ACTIVE, $joinedOn);
        }

        collect($this->trainers)->each(fn (Trainer $trainer) => CenterTrainer::reassignCurrentCenter($trainer));

        return $this;
    }

    public function createUsers()
    {
        $gangnam = $this->centers['강남점'];

        /*
         * 화면 예시 회원 (가입한 지 며칠 전인지). 체크인이 없는 회원은 마지막 방문을 가입일로 본다 (휴면 판단).
         * 회원권, 이용권, 결제, 연결은 가입일 뒤다 (11): 이지훈은 12개월 회원권 시작(254일 전까지), 정태우는 이용권 시작(3개월 전, 92일 전까지),
         * 서나래는 이용권 시작(7개월 전, 215일 전까지)보다 앞에 가입했다. 셋 다 체크인이 있거나 만료, 만료 임박이라 가입일이 상태를 바꾸지 않는다
         */
        $users = [
            '이지훈' => 260, '박지영' => 100, '김민지' => 30, '이도윤' => 120, '정태우' => 95, '최유진' => 3, '유다인' => 150,
            '박서연' => 380, '조현우' => 60, '김재현' => 430, '한지원' => 400, '임수아' => 270, '노수민' => 290, '문지호' => 2,
            '정태호' => 2, '이수민' => 120, '김다은' => 80, '최우진' => 10, '서나래' => 220,
            '박민지' => 60, '지은경' => 60, '이승재' => 60, '정인범' => 60, '우돌석' => 60,
        ];

        foreach ($users as $name => $joinedDaysAgo) {
            $user = User::factory()->create([
                'name' => $name,
                'contact' => $this->nextContact(),
                'center_id' => $gangnam->id,
            ]);

            $this->centerUsers[$name] = CenterUser::factory()->create([
                'center_id' => $gangnam->id,
                'user_id' => $user->id,
                'email' => self::OWNER_BOARD_EMAILS[$name] ?? null,
                'joined_on' => today()->subDays($joinedDaysAgo)->toDateString(),
                'linked_at' => now()->subDays($joinedDaysAgo),
            ]);
        }

        // 대표가 추가해 앱과 이어지지 않은 회원 (대표 웹 연동필요). 이 번호로 회원 가입해 강남점을 고르면 이 행에 이어진다 (01 가입 연결 확인)
        $this->centerUsers['송예진'] = CenterUser::factory()->unlinked()->create([
            'center_id' => $gangnam->id,
            'name' => '송예진',
            'contact' => '01055663344',
            'email' => 'yejin@gmail.com',
            'joined_on' => today()->subDays(5)->toDateString(),
        ]);

        // 아무 데이터 없는 회원 (빈 화면 확인). 팩토리 무작위 이름이 다른 시더 회원 이름과 겹치면 대표 회원 표 확인이 이름으로 행을 찾지 못해 이름을 정해 둔다
        $emptyUser = User::factory()->create(['name' => '한가람', 'contact' => '01000000001', 'center_id' => $gangnam->id]);
        CenterUser::factory()->create(['center_id' => $gangnam->id, 'user_id' => $emptyUser->id]);

        // 센터를 고르지 않은 회원 (로그인 뒤 센터 선택으로 가는지 확인)
        User::factory()->create(['contact' => '01000000002', 'center_id' => null]);

        /*
         * 탈퇴한 회원. 복구 기간 7일 안인 3일 전은 계정 복구, 7일이 지난 10일 전은 같은 번호 새 가입을 확인한다 (01).
         * 사유는 PT 가격, 10일 전은 사유를 고르지 않은 탈퇴다 (16). 번호 끝자리는 예전 탈퇴 날(10일 전, 40일 전)에서 왔다.
         * 3일 전 탈퇴는 계정복구 모달 카드(닉네임, 가입일, 지금 센터)를 그리게 닉네임과 지금 센터(아래 강남점 명부 행의 센터)를 두고,
         * 탈퇴보다 120일 앞에 강남점을 골라 가입했다 (가입하며 고른 센터의 명부 행과 이어진 때가 가입 시각이다)
         */
        $withdrawnAt = now()->subDays(3);
        $withdrawnSignedUpAt = $withdrawnAt->copy()->subDays(120);
        $withdrawnUser = User::factory()->withdrawn(3)->create([
            'name' => '윤하준',
            'nickname' => '하준',
            'contact' => '01000000010',
            'center_id' => $gangnam->id,
            'withdraw_reason' => WithdrawReason::PRICE,
            'terms_agreed_at' => $withdrawnSignedUpAt,
            'created_at' => $withdrawnSignedUpAt,
        ]);
        User::factory()->withdrawn(10)->create(['contact' => '01000000040']);

        /*
         * 3일 전 탈퇴한 회원의 강남점 명부 행. 03 대시보드 앱 이용중 회원은 탈퇴한 뒤 시각에 세지 않아 비교 날(한 달 전)에는 들고 지금은 빠진다.
         * 대표 회원 표에는 탈퇴한 회원으로 보인다 (정해야할것 16-9). 대표 회원 표가 행을 이름으로 찾아 이름을 정해 두었다
         */
        CenterUser::factory()->create([
            'center_id' => $gangnam->id,
            'user_id' => $withdrawnUser->id,
            'joined_on' => $withdrawnSignedUpAt->toDateString(),
            'linked_at' => $withdrawnSignedUpAt,
        ]);

        return $this;
    }

    /*
     * 대표 대시보드 앱 이용중 회원 "312명", "+9 명" 을 채우는 강남점 앱 회원 (03 KPI). 화면 예시 회원(00 시더)만으로는 모자라 이름을 번호로 지은 회원을 더한다.
     * 비교 날(한 달 전 같은 날) 23:59:59 앞에 이어진 회원은 지난달 1일보다 앞에, 비교 날 뒤에 이어진 회원은 어제부터 하루씩 앞의 날에 앱과 이어졌다.
     * 가입일(joined_on)은 모두 화면 예시 회원 가운데 가장 이른 가입일보다 앞이라 가입일 최근순인 대표 회원 표 첫 화면에 화면 예시 회원만 나오고
     * 이번달 가입 수에 들지 않는다 (대표가 먼저 명부에 등록하고 회원이 나중에 앱을 깔았다). 이용권, 출석(createDashboardKpis)은 가입일과 앱 연결 뒤다.
     * 대표 회원 표, 트레이너 회원 목록이 행을 이름으로 찾아 번호로 이름이 겹치지 않게 한다. 수백 명이라 한 번에 넣는다 (TestSeederDatesTest 가 시더를 여러 번 돌린다)
     */
    public function createAppUsers()
    {
        $gangnam = $this->centers['강남점'];
        $earlierCount = self::DASHBOARD_PREVIOUS_APP_USER_COUNT - CenterUser::countLinkedAt($gangnam->id, today()->subMonthNoOverflow()->endOfDay());
        $laterCount = self::DASHBOARD_APP_USER_COUNT - CenterUser::countLinkedAt($gangnam->id, today()->endOfDay()) - $earlierCount;

        if ($earlierCount < 0 || $laterCount < 0) {
            throw new RuntimeException("대시보드 앱 이용중 회원을 맞출 수 없습니다 (비교 날 앞 {$earlierCount}, 뒤 {$laterCount}).");
        }

        $previousMonthStart = today()->startOfMonth()->subMonthNoOverflow();
        $earliestJoinedOn = Carbon::parse(CenterUser::withTrashed()->where('center_id', $gangnam->id)->min('joined_on'));
        $linkedAts = [
            ...Collection::times($earlierCount, fn (int $number) => $previousMonthStart->copy()->subDays(1 + ($number - 1) % 180)->setTime(10, 0)->addMinutes(intdiv($number - 1, 180))),
            ...Collection::times($laterCount, fn (int $number) => now()->subDays($number)),
        ];

        $lastUserId = User::withTrashed()->max('id');
        collect($linkedAts)
            ->map(fn (Carbon $linkedAt, int $index) => [
                'name' => self::APP_USER_NAME_PREFIX . ' ' . ($index + 1),
                'contact' => $this->nextContact(),
                'center_id' => $gangnam->id,
                'terms_agreed_at' => $linkedAt->format('Y-m-d H:i:s'),
                'created_at' => $linkedAt->format('Y-m-d H:i:s'),
                'updated_at' => $linkedAt->format('Y-m-d H:i:s'),
            ])
            ->chunk(self::INSERT_CHUNK_SIZE)
            ->each(fn (Collection $chunk) => User::query()->insert($chunk->values()->all()));
        $users = User::query()->where('id', '>', $lastUserId)->orderBy('id')->get(['id', 'name', 'contact'])->values();

        $lastCenterUserId = CenterUser::withTrashed()->max('id');
        $users
            ->map(fn (User $user, int $index) => [
                'center_id' => $gangnam->id,
                'user_id' => $user->id,
                'name' => $user->name,
                'contact' => $user->contact,
                'joined_on' => $earliestJoinedOn->copy()->subDays(1 + $index % 120)->toDateString(),
                'linked_at' => $linkedAts[$index]->format('Y-m-d H:i:s'),
                'created_at' => $linkedAts[$index]->format('Y-m-d H:i:s'),
                'updated_at' => $linkedAts[$index]->format('Y-m-d H:i:s'),
            ])
            ->chunk(self::INSERT_CHUNK_SIZE)
            ->each(fn (Collection $chunk) => CenterUser::query()->insert($chunk->values()->all()));

        $appUserIds = CenterUser::query()->where('id', '>', $lastCenterUserId)->orderBy('id')->pluck('id');
        $this->appUserIds = $appUserIds->take($earlierCount)->all();
        $this->laterAppUserIds = $appUserIds->slice($earlierCount)->values()->all();

        return $this;
    }

    public function createProducts()
    {
        $gangnam = $this->centers['강남점'];

        // 설정 헬스장 상품 회원권 카드 (SettingsMembershipCard)
        foreach ([[1, 89000, 1], [3, 240000, 1], [6, 450000, 1], [12, 790000, 0]] as [$months, $price, $isVisible]) {
            MembershipProduct::factory()->create([
                'center_id' => $gangnam->id,
                'name' => "정기 {$months}개월",
                'months' => $months,
                'price' => $price,
                'is_visible' => $isVisible,
            ]);
        }

        // 김민수 PT 상품관리 (ProductBoard, SettingsPtProductCard). 화면에 값이 없는 칸은 이름에 맞춰 채웠다
        $products = [
            ['name' => '1회 PT권', 'subtitle' => '신규회원 한정!', 'lesson_count' => 1, 'price' => 60000, 'valid_months' => 12],
            ['name' => 'PT 15회', 'subtitle' => '여름맞이 몸만들기', 'lesson_count' => 15, 'price' => 800000, 'valid_months' => 6],
            ['name' => 'PT 30회', 'subtitle' => '바디프로필 준비하기', 'lesson_count' => 30, 'price' => 2000000, 'valid_months' => 12],
        ];

        foreach ($products as $product) {
            $this->ptProducts[$product['name']] = PtProduct::factory()->create([
                ...$product,
                'center_id' => $gangnam->id,
                'trainer_id' => $this->trainers['김민수']->id,
            ]);
        }

        $this->ptProducts['PT 무료 체험'] = PtProduct::factory()->trial()->create([
            'center_id' => $gangnam->id,
            'trainer_id' => $this->trainers['김민수']->id,
        ]);

        // 분기 확인용 (화면 값 아님): 박정호 숨긴 상품, 김민수 짐무드 선릉점 상품, 김민수 지운 상품. 김민수 상품관리에는 선릉점 상품과 지운 상품이 안 보이고, 대표 카드에는 박정호 숨긴 상품이 보인다
        PtProduct::factory()->hidden()->create([
            'center_id' => $gangnam->id,
            'trainer_id' => $this->trainers['박정호']->id,
            'name' => 'PT 10회',
            'lesson_count' => 10,
            'price' => 700000,
        ]);
        $this->ptProducts['선릉점 PT 10회'] = PtProduct::factory()->create([
            'center_id' => $this->centers['짐무드 선릉점']->id,
            'trainer_id' => $this->trainers['김민수']->id,
            'name' => '선릉점 PT 10회',
            'lesson_count' => 10,
            'price' => 650000,
        ]);
        PtProduct::factory()->create([
            'center_id' => $gangnam->id,
            'trainer_id' => $this->trainers['김민수']->id,
            'name' => 'PT 20회',
            'lesson_count' => 20,
            'price' => 1500000,
        ])->delete();

        // 신청내역 카드가 가리키는 상품 (07). 이지원 무료 체험(0원, 1회 60분)과 박서연 "PT 상담". PT 상담은 화면에 가격이 없어 0원 1회 60분으로 두어 무료 체험 종류다
        $this->ptProducts['이지원 PT 무료 체험'] = PtProduct::factory()->trial()->create([
            'center_id' => $gangnam->id,
            'trainer_id' => $this->trainers['이지원']->id,
        ]);
        $this->ptProducts['PT 상담'] = PtProduct::factory()->trial()->create([
            'center_id' => $gangnam->id,
            'trainer_id' => $this->trainers['박서연']->id,
            'name' => 'PT 상담',
        ]);

        return $this;
    }

    public function createMemberships()
    {
        // 회원권 정보 예시: 12개월 회원권이 112일 남음
        $this->createMembership('이지훈', '헬스장 이용권', 12, 790000, today()->addDays(112)->subMonths(12)->addDay(), today()->addDays(112));

        // 대표 회원 관리 상태 예시
        // 만료 임박: 회원권이 나흘 뒤에 끝난다 (이용권 기준 만료 임박은 아래 정태우, 임수아)
        $this->createMembership('김민지', '정기 1개월', 1, 89000, today()->subDays(26), today()->addDays(4));
        $this->createMembership('최유진', '정기 6개월', 6, 450000, today()->subDays(3), today()->addMonths(6)->subDays(3));
        $this->createMembership('노수민', '정기 3개월', 3, 240000, today()->subMonth(), today()->addMonths(2));
        $this->createMembership('송예진', '정기 1개월', 1, 89000, today()->subDays(5), today()->addMonth()->subDays(5));
        // 만료: 회원권이 열흘 전에 끝났다
        $this->createMembership('이도윤', '정기 3개월', 3, 240000, today()->subMonths(3)->subDays(10), today()->subDays(10));

        foreach (['박민지', '지은경', '이승재', '정인범', '우돌석'] as $name) {
            $this->createMembership($name, '정기 6개월', 6, 450000, today()->subDays(60), today()->addMonths(4));
        }

        return $this;
    }

    /*
     * 김민수 이용권은 회당 금액이 모두 90,000 원이다 (이번달 PT 현황 예상 정산 6,120,000 = 68회 x 90,000, 10 SEEDER).
     * 정태호 PT 15회는 상품(800,000)으로 만들었고 완료 수업이 없어 정산에 들어가지 않는다
     */
    public function createPtTickets()
    {
        $today = today();

        /*
         * 이지훈: 잔여 PT 18 / 30회, 트레이너 홈 19:00 "11회차", 회원 상세 "11번째".
         * 세 값이 같이 맞게 완료 10회, 오늘 19:00 예정(11회차), 사흘 뒤 예정(12회차)으로 둔다 (CANCELED 가 아닌 수업 12개라 잔여 18)
         */
        $ticket = $this->createPtTicket('이지훈', '김민수', '여름맞이 특가 PT 30회권', 30, 2700000, $today->copy()->subMonths(2), $today->copy()->addMonths(2), 10, TrainerUserSource::CODE);
        $this->setLeeJihoonPastLessonMinutes($ticket);
        // 오늘 19:00 은 08 수업일지 시더가 진행 중으로 바꾼다 (수업 진행 중 화면). 사흘 뒤 12회차는 마이피티 다가오는 일정에 남는 예정 수업이다 (08 설계의 다음 날 수업)
        $this->createLesson($ticket, 11, $today->copy()->setTime(19, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 12, $today->copy()->addDays(3)->setTime(19, 0), LessonStatus::SCHEDULED);

        // 트레이너 홈 오늘의 일정 (08:00 박지영 상체 4회차 완료 ~ 21:00 최우진 2회차). 08:00, 10:00 수업은 시더를 돌린 시각에 끝나 있을 때만 완료다
        $ticket = $this->createPtTicket('박지영', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(60), $today->copy()->addDays(5), 3, TrainerUserSource::CODE);
        $this->createLesson($ticket, 4, $today->copy()->setTime(8, 0), $this->getTodayLessonStatus($today->copy()->setTime(8, 0)));

        $ticket = $this->createPtTicket('이수민', '김민수', 'PT 20회', 20, 1800000, $today->copy()->subMonths(3), $today->copy()->addMonths(3), 11);
        $this->createLesson($ticket, 12, $today->copy()->setTime(10, 0), $this->getTodayLessonStatus($today->copy()->setTime(10, 0)));

        // 신규: 이틀 전에 이어졌고 완료 수업이 없다
        $ticket = $this->createPtTicket('정태호', '김민수', 'PT 15회', 15, 800000, $today->copy()->subDays(2), $today->copy()->addMonths(6), 0, TrainerUserSource::TICKET, $this->ptProducts['PT 15회']);
        $this->createLesson($ticket, 1, $today->copy()->setTime(14, 0), LessonStatus::SCHEDULED);

        $ticket = $this->createPtTicket('김다은', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(50), $today->copy()->addMonths(4), 6);
        $this->createLesson($ticket, 7, $today->copy()->setTime(20, 0), LessonStatus::SCHEDULED);
        // 전체 일정 목록과 건수에서 빠지는 것 확인용 (08): 같은 날 취소한 수업. 취소한 수업은 회차를 세지 않아 20:00 수업도 7회차다
        $this->createLesson($ticket, 7, $today->copy()->setTime(16, 0), LessonStatus::CANCELED);

        $ticket = $this->createPtTicket('최우진', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(10), $today->copy()->addMonths(6), 1);
        $this->createLesson($ticket, 2, $today->copy()->setTime(21, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 3, $today->copy()->setTime(22, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 4, $today->copy()->setTime(23, 0), LessonStatus::SCHEDULED);

        $this->createSeolleungTodayLesson();

        // 대표 회원 관리 진행 횟수 예시 (18/24 진행, 12/12 완료 등)
        $this->createPtTicket('박서연', '김민수', 'PT 24회', 24, 2160000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 18);
        $this->createPtTicket('한지원', '김민수', 'PT 24회', 24, 2160000, $today->copy()->subMonths(5), $today->copy()->addMonth(), 22);
        $this->createPtTicket('유다인', '박정호', 'PT 24회', 24, 2640000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 15);
        $this->createPtTicket('조현우', '최유리', 'PT 6회', 6, 720000, $today->copy()->subDays(40), $today->copy()->addMonths(2), 4);
        $ticket = $this->createPtTicket('문지호', '정도윤', 'PT 12회', 12, 1380000, $today->copy(), $today->copy()->addMonths(4), 0);
        /*
         * 김민수 전체 일정에서 빠지는 것 확인용 (08): 같은 날 다른 트레이너 수업. 설계서는 박정호 수업이지만 박정호 회원(유다인 15/24, 임수아 3/12)의 이용권에 더하면
         * 대표 회원 관리 진행 횟수가 Figma 값과 달라져, 진행 횟수가 화면에 없는 문지호의 정도윤 이용권에 둔다
         */
        $this->createLesson($ticket, 1, $today->copy()->setTime(17, 0), LessonStatus::SCHEDULED);
        // 만료 임박: 오늘 + 6일, 오늘 + 7일에 끝난다
        $this->createPtTicket('정태우', '이서연', 'PT 12회', 12, 1380000, $today->copy()->subMonths(3), $today->copy()->addDays(6), 5);
        $this->createPtTicket('임수아', '박정호', 'PT 12회', 12, 1380000, $today->copy()->subMonths(3), $today->copy()->addDays(7), 3);
        // 만료: 12회를 모두 완료했다
        $this->createPtTicket('김재현', '이서연', 'PT 12회', 12, 1380000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 12);
        // 만료: 만료일이 지났다 (트레이너 회원 목록 재등록 권유 행)
        $this->createPtTicket('서나래', '김민수', 'PT 10회', 10, 900000, $today->copy()->subMonths(7), $today->copy()->subMonth(), 8);

        return $this;
    }

    /*
     * 마이피티 지난 수업 4장의 수업 시간 (08, LEE_JIHOON_PAST_LESSON_MINUTES). 뒤 단계(리뷰, 후기 요청 메시지)가 끝난 시각을 보고 만들어 이용권을 만들자마자 바꾼다.
     * 예정(60분)보다 긴 수업은 그만큼 일찍 시작해 예정 끝 시각에 끝난다. 그 트레이너의 앞뒤 정각 수업과 실제 시각이 겹치지 않는다
     */
    private function setLeeJihoonPastLessonMinutes(PtTicket $ticket): void
    {
        $ticket->lessons()
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->take(count(self::LEE_JIHOON_PAST_LESSON_MINUTES))
            ->get()
            ->each(function (Lesson $lesson, int $index) use ($ticket) {
                $minutes = self::LEE_JIHOON_PAST_LESSON_MINUTES[$index];
                $startedAt = Carbon::parse($lesson->scheduled_started_at)->subMinutes(max(0, $minutes - $ticket->lesson_minutes));
                $endedAt = $startedAt->copy()->addMinutes($minutes);

                $lesson->update(['started_at' => $startedAt->format('Y-m-d H:i:s'), 'ended_at' => $endedAt->format('Y-m-d H:i:s')]);
            });
    }

    /*
     * 김민수 전체 일정에서 빠지는 것 확인용 (08): 같은 날 짐무드 선릉점 05:00 수업. 선릉점 대표가 등록해 앱과 이어지지 않은 회원이라 회원앱 화면에 나오지 않는다.
     * 바쁜 시간은 센터와 상관없이 세므로 김민수의 어느 요일 가능시간(가장 이른 것이 화요일 06:00)과도 겹치지 않는 새벽에 둔다. 겹치면 07 시간표의 그 칸이 마감으로 바뀐다.
     * 이용권은 선릉점 PT 10회 상품 값이고, 한 달 전에 등록해 이어졌다
     */
    private function createSeolleungTodayLesson(): void
    {
        $seolleung = $this->centers['짐무드 선릉점'];
        $product = $this->ptProducts['선릉점 PT 10회'];
        $registeredOn = today()->subMonth();

        $centerUser = CenterUser::factory()->unlinked()->create([
            'center_id' => $seolleung->id,
            'name' => '오하늘',
            'contact' => '01077778888',
            'joined_on' => $registeredOn->toDateString(),
        ]);
        $ticket = PtTicket::factory()->create([
            'center_id' => $seolleung->id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $this->trainers['김민수']->id,
            'pt_product_id' => $product->id,
            'name' => $product->name,
            'type' => PtProductType::NORMAL,
            'lesson_count' => $product->lesson_count,
            'lesson_minutes' => 60,
            'price' => $product->price,
            'started_on' => $registeredOn->toDateString(),
            'expired_on' => $registeredOn->copy()->addMonths(6)->toDateString(),
            'created_at' => $registeredOn->copy()->setTime(9, 0),
            'updated_at' => $registeredOn->copy()->setTime(9, 0),
        ]);
        TrainerUser::factory()->create([
            'trainer_id' => $this->trainers['김민수']->id,
            'center_user_id' => $centerUser->id,
            'source' => TrainerUserSource::TICKET,
            'created_at' => $registeredOn->copy()->setTime(9, 0),
            'updated_at' => $registeredOn->copy()->setTime(9, 0),
        ]);

        $startedAt = today()->setTime(5, 0);
        $this->createLesson($ticket, 1, $startedAt, $this->getTodayLessonStatus($startedAt));
    }

    /*
     * 대시보드 오늘의 트레이너별 일정 카드 (03). 트레이너마다 Figma 행 시각에 앱 회원(createAppUsers)의 수업을 둔다.
     * 수업마다 회원 한 명이 지난달 1일 07:00 즈음에 산 그 트레이너 PT 10회 이용권을 쓴다 (KPI 지난달 PT 등록 건수에 든다).
     * 상태는 시더를 돌린 시각에 끝나 있을 때만 완료다. 빠지는 것 확인용으로 최유리 오늘 취소 수업, 이서연 어제 수업을 같은 이용권에 둔다
     * (김민수 오늘 취소 수업, 짐무드 선릉점 수업은 08 시더에 있다). 결제 내역 1회 PT 수업(10 시더)보다 먼저 만들어 그 수업이 이 시각을 피한다
     */
    public function createDashboardTrainerLessons()
    {
        $ticketCreatedAt = today()->startOfMonth()->subMonthNoOverflow()->setTime(7, 0);

        foreach (self::DASHBOARD_TRAINER_LESSONS as $trainerName => $times) {
            foreach ($times as $index => $time) {
                $ticket = $this->createAppUserPtTicket($this->trainers[$trainerName], $ticketCreatedAt->copy()->addMinutes($this->appUserTicketCount));
                $round = 1;

                if ($index === 0 && $trainerName === '이서연') {
                    $yesterdayAt = $this->getFreeStartAtOrBefore($ticket->trainer_id, today()->subDay()->setTimeFromTimeString(self::DASHBOARD_YESTERDAY_LESSON_TIME), 60);
                    $this->createLesson($ticket, $round++, $yesterdayAt, LessonStatus::COMPLETED);
                }

                if ($index === 0 && $trainerName === '최유리') {
                    $this->createLesson($ticket, $round, $this->getFreeTodayAt($ticket->trainer_id, self::DASHBOARD_CANCELED_LESSON_TIME), LessonStatus::CANCELED);
                }

                $startedAt = $this->getFreeTodayAt($ticket->trainer_id, $time);
                $this->createLesson($ticket, $round, $startedAt, $this->getTodayLessonStatus($startedAt));
            }
        }

        return $this;
    }

    // 오늘 그 시각. 그 트레이너에게 겹치는 수업(CANCELED 제외)이 있으면 화면 행 시각을 지킬 수 없어 멈춘다
    private function getFreeTodayAt(int $trainerId, string $time): Carbon
    {
        $startedAt = today()->setTimeFromTimeString($time);

        if (self::overlapsAny($startedAt, 60, Availability::getBusyRanges($trainerId, $startedAt, $startedAt->copy()->addHour()))) {
            throw new RuntimeException("트레이너 {$trainerId} 의 오늘 {$time} 에 다른 수업이 있습니다.");
        }

        return $startedAt;
    }

    /*
     * 다음 차례 앱 회원의 그 트레이너 PT 10회 이용권 (03). 그 시각에 사서 PT 이용권 경로(TICKET)로 이어졌다.
     * 수업이 없으면 6개월 동안 살아 있는 이용권이고 결제는 남기지 않는다 (10 결제 내역, 매출이 바뀌지 않게)
     */
    private function createAppUserPtTicket(Trainer $trainer, Carbon $createdAt): PtTicket
    {
        $centerUserId = $this->appUserIds[$this->appUserTicketCount++] ?? throw new RuntimeException('이용권을 넣을 앱 회원이 모자랍니다.');
        $this->appUserTrainerIds[$centerUserId] = $trainer->id;

        $ticket = PtTicket::factory()->create([
            'center_id' => $this->centers['강남점']->id,
            'center_user_id' => $centerUserId,
            'trainer_id' => $trainer->id,
            'name' => 'PT 10회',
            'type' => PtProductType::NORMAL,
            'lesson_count' => 10,
            'lesson_minutes' => 60,
            'price' => 900000,
            'started_on' => $createdAt->toDateString(),
            'expired_on' => $createdAt->copy()->addMonths(6)->toDateString(),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        TrainerUser::factory()->create([
            'trainer_id' => $trainer->id,
            'center_user_id' => $centerUserId,
            'source' => TrainerUserSource::TICKET,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return $ticket;
    }

    /*
     * 결제 내역 표 8행 (PaymentBoard). 결제 시각은 화면의 05.20 을 오늘로 보고 오늘부터 사흘 전까지다.
     * 오늘 행은 시더를 그 시각 전에 돌리면 지금보다 앞으로 당긴다. 행마다 1분씩 더 당겨 표 순서가 그대로다.
     * PT 결제는 행마다 산 때의 값(상품명 "1회 PT", 표의 금액)으로 1회 이용권을 만들어 잇는다.
     * 김민수가 아닌 트레이너의 1회 PT 는 수업을 마치고 결제해 남은 횟수가 없다 (대표 회원 표의 만료 임박 임수아 같은 상태가 바뀌지 않게).
     * 김민수 행은 이번달 PT 현황 예상 정산(회당 90,000)이 바뀌지 않게 수업을 두지 않는다.
     * 송예진은 대표 회원 표에 트레이너가 없고 정기 1개월(89,000)이라 표의 "김민수 / 1회 PT" 대신 회원권 결제로 둔다
     */
    public function createPayments()
    {
        $rows = [
            // 회원, 트레이너, 며칠 전, 시각, 금액, 할부 개월
            ['유다인', '박정호', 0, '14:22', 2640000, 0],
            ['문지호', '정도윤', 0, '11:08', 1380000, 3],
            ['박서연', '김민수', 1, '19:45', 2640000, 0],
            ['정태우', '이서연', 1, '16:30', 1380000, 0],
            ['조현우', '최유리', 2, '20:10', 720000, 0],
            ['한지원', '김민수', 2, '13:55', 120000, 0],
            ['임수아', '박정호', 3, '18:20', 1380000, 3],
        ];

        foreach ($rows as $index => [$userName, $trainerName, $daysAgo, $time, $price, $installmentMonths]) {
            $paidAt = today()->subDays($daysAgo)->setTimeFromTimeString($time)->min(now()->subMinutes($index + 1))->copy();

            if ($trainerName !== '김민수' && $userName !== '정태우') {
                $this->createUsedSinglePtPayment($userName, $trainerName, $price, $paidAt, PaymentMethod::CARD, $installmentMonths);

                continue;
            }

            $ticket = $this->createSinglePtTicket($userName, $trainerName, '1회 PT', $price, $paidAt);
            $payment = $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, $installmentMonths);

            // 결제(어제 16:30) 뒤에 환불했다 (표의 "- ₩1,380,000")
            if ($userName === '정태우') {
                $refundedAt = $paidAt->copy()->setTime(17, 0)->format('Y-m-d H:i:s');
                $payment->update(['status' => PaymentStatus::REFUNDED, 'refunded_at' => $refundedAt, 'refund_amount' => $price]);
                $ticket->update(['refunded_at' => $refundedAt]);
            }
        }

        // 회원권 결제 (11 대표 회원 등록이 남기는 결제). 시작일에 결제했고, 송예진은 표의 마지막 행(사흘 전 10:00)이다. 현금, 계좌이체를 하나씩 둔다
        $membershipMethods = ['김민지' => PaymentMethod::CASH, '최유진' => PaymentMethod::TRANSFER];

        foreach ($this->centerUsers as $userName => $centerUser) {
            foreach ($centerUser->memberships()->get() as $membership) {
                $paidAt = $userName === '송예진'
                    ? $this->getPaymentBoardLastRowAt()
                    : Carbon::parse($membership->started_on)->setTime(9, 30);

                $this->createMembershipPayment($membership, $paidAt, $membershipMethods[$userName] ?? PaymentMethod::CARD);
            }
        }

        return $this;
    }

    /*
     * 트레이너 김민수 이번달 PT 현황: 결제 12건, 완료 수업 68회, 예상 정산 6,120,000 원 (68회 x 회당 90,000).
     * 앞 단계가 만든 김민수 결제, 수업 가운데 이번달에 드는 수가 시더를 돌리는 날짜에 따라 달라서 이번달 수를 세고 모자란 만큼 더한다.
     * 완료 수업은 이번달의 이번 주 앞 날에만 두어 오늘 일정(트레이너 홈)과 이번 주 일정(일정_트레이너)이 바뀌지 않는다. 그런 날이 없으면(1일이 든 주) 수업을 더하지 않는다.
     * 정산 결제는 결제 내역 표 첫 페이지가 화면 8행 그대로 보이게 표 마지막 행(사흘 전 10:00)보다 앞에 둔다.
     * 그 앞에 이번달 시각이 없는 1 ~ 3일에는 정산 결제를 지난달에 두어 이번달 결제가 12건이 되지 않는다
     */
    public function createSettlement()
    {
        $gangnam = $this->centers['강남점'];
        $kimMinsu = $this->trainers['김민수'];
        $monthStart = today()->startOfMonth();
        $paymentLimit = $this->getPaymentBoardLastRowAt();
        $canPayThisMonth = $monthStart->lt($paymentLimit);

        // 정산 결제 시각: 원하는 시각을 표 마지막 행 앞으로, 이번달에 둘 수 있으면 이번달 안으로 옮긴다. 결제마다 1분씩 비켜 겹치지 않게 한다
        $slot = 0;
        $getSettlementPaidAt = function (Carbon $wantedAt) use ($monthStart, $paymentLimit, $canPayThisMonth, &$slot): Carbon {
            $slot++;
            $paidAt = $wantedAt->copy()->min($paymentLimit->copy()->subMinutes($slot))->copy();

            return $canPayThisMonth ? $paidAt->max($monthStart->copy()->addMinutes($slot))->copy() : $paidAt;
        };

        /*
         * 결제 내역 행 이지훈 90,000 원 3건 (화면 5/12, 5/9, 5/7 은 05.20 에서 8, 11, 13일 전이다).
         * 1회 PT권 상품으로 산 때의 값이라 지금 상품 가격(60,000)과 다르다. 수업 전이라 회원 상세 "11번째" 가 바뀌지 않는다
         */
        foreach ([8, 11, 13] as $daysAgo) {
            $paidAt = $getSettlementPaidAt(today()->subDays($daysAgo)->setTime(15, 0));
            $ticket = $this->createSinglePtTicket('이지훈', '김민수', '1회 PT권', 90000, $paidAt, $this->ptProducts['1회 PT권']);
            $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, 0);
        }

        // 정산 수업을 채울 회원 (06 리뷰, 07 일정 예시 이름). 이번달 1일 새벽에 PT 30회 2,700,000 원을 샀다 (1 ~ 3일에는 지난달)
        $userNames = ['박민지', '지은경', '이승재', '정인범', '우돌석'];
        $thirtyTickets = collect($userNames)->map(function (string $userName, int $index) use ($monthStart, $getSettlementPaidAt) {
            $paidAt = $getSettlementPaidAt($monthStart->copy()->setTime(5, 0)->addMinutes($index * 10));
            $ticket = $this->createPtTicket($userName, '김민수', 'PT 30회', 30, 2700000, $paidAt, $paidAt->copy()->addMonths(6), 0);
            $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, 0);

            return $ticket;
        });

        // 결제가 12건이 되게 1회 PT권 결제를 더한다. 수업 전이라 정산에 들어가지 않는다
        if ($canPayThisMonth) {
            $paymentCount = Payment::query()
                ->where('center_id', $gangnam->id)
                ->where('trainer_id', $kimMinsu->id)
                ->paidWithin($monthStart->toDateString(), today()->endOfMonth()->toDateString())
                ->count();

            for ($index = 0; $index < self::KIM_MINSU_MONTH_PAYMENT_COUNT - $paymentCount; $index++) {
                $paidAt = $getSettlementPaidAt($monthStart->copy()->addDays($index)->setTime(16, 0));
                $ticket = $this->createSinglePtTicket($userNames[$index % count($userNames)], '김민수', '1회 PT권', 90000, $paidAt, $this->ptProducts['1회 PT권']);
                $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, 0);
            }
        }

        if (today()->isSameDay($monthStart)) {
            return $this;
        }

        /*
         * 완료 수업이 68회가 되게 PT 30회 이용권에 수업을 더한다. 이번 주 일정(일정_트레이너)이 화면 칸 그대로 보이게 이번 주 앞 날(getSettlementLessonDates)에만 두고,
         * 날마다 06:00 ~ 23:00 정각 가운데 김민수에게 수업이 없는 시각을 날짜마다 앞 시각부터 돌아가며 고른다 (한 트레이너 수업은 겹치지 않는다).
         * 하루 18칸이라 그 날이 3일 이하(이번달 첫 주)면 68회를 다 채우지 못하고 넣을 수 있는 만큼만 넣는다. 회차가 시각 순서가 되게 시각 순으로 만들고 이용권을 돌아가며 고른다
         */
        $lessonCount = Lesson::query()
            ->where('center_id', $gangnam->id)
            ->where('trainer_id', $kimMinsu->id)
            ->where('status', LessonStatus::COMPLETED)
            ->whereBetween('scheduled_started_at', [$monthStart->format('Y-m-d H:i:s'), today()->endOfMonth()->format('Y-m-d H:i:s')])
            ->count();
        $missingCount = max(0, self::KIM_MINSU_MONTH_LESSON_COUNT - $lessonCount);

        $freeStartsByDay = collect(self::getSettlementLessonDates())->map(function (Carbon $date) use ($kimMinsu) {
            $busyRanges = Availability::getBusyRanges($kimMinsu->id, $date, $date->copy()->addDay());

            return collect(self::SETTLEMENT_LESSON_HOURS)
                ->map(fn (int $hour) => $date->copy()->setTime($hour, 0))
                ->reject(fn (Carbon $startedAt) => self::overlapsAny($startedAt, 60, $busyRanges))
                ->values();
        });
        $startedAts = collect(array_keys(self::SETTLEMENT_LESSON_HOURS))
            ->flatMap(fn (int $order) => $freeStartsByDay->map(fn (Collection $startedAts) => $startedAts->get($order))->filter())
            ->take($missingCount)
            ->sortBy(fn (Carbon $startedAt) => $startedAt->timestamp)
            ->values();
        $rounds = array_fill(0, $thirtyTickets->count(), 0);

        foreach ($startedAts as $index => $startedAt) {
            $ticketIndex = $index % $thirtyTickets->count();
            $rounds[$ticketIndex]++;

            $this->createLesson($thirtyTickets[$ticketIndex], $rounds[$ticketIndex], $startedAt, LessonStatus::COMPLETED);
        }

        // 계산에서 빠지는 것 확인용: 이번달 취소 수업 (이번달 예정 수업, 지난달 완료 수업은 앞 단계에 있다)
        $this->createLesson($thirtyTickets[0], $rounds[0] + 1, today()->subDay()->setTime(18, 0), LessonStatus::CANCELED);

        return $this;
    }

    /*
     * 일정_트레이너 Figma 마감 칸 (김민수 강남점, 60분, 07). 지난 날은 완료, 오늘 뒤는 예정이다. 오늘 수업은 트레이너 홈 오늘의 일정 행 그대로 두려고 만들지 않는다.
     * 뒤 단계 수업이 이 시각을 피하게 가장 먼저 만든다. 회원마다 김민수 PT 10회(회당 90,000) 이용권을 따로 두어 정산 회당 금액이 그대로다
     */
    public function createKimMinsuWeekLessons()
    {
        foreach (self::KIM_MINSU_WEEK_LESSONS as [$day, $time, $userName]) {
            $startedAt = Weekday::getDateInWeek($day, today())->setTimeFromTimeString($time);

            if ($startedAt->isToday()) {
                continue;
            }

            $ticket = $this->createPtTicket($userName, '김민수', 'PT 10회', 10, 900000, Weekday::getMonday(today())->subWeeks(2), today()->addMonths(4), 0);
            $this->createLesson($ticket, 1, $startedAt, $this->getTodayLessonStatus($startedAt));
        }

        return $this;
    }

    /*
     * 정산 채우기 수업을 두는 날: 이번달 1일부터 이번 주 앞 날(지난주 일요일, 월요일에 돌리면 어제)까지. 이번 주 일정은 화면 칸 그대로 둔다.
     * 1일에 돌리면 지난 날이 없어 빈 배열이다
     */
    public static function getSettlementLessonDates(): array
    {
        $monthStart = today()->startOfMonth();
        $lastDate = Weekday::getMonday(today())->subDay()->min(today()->subDay())->copy();

        if ($lastDate->lt($monthStart)) {
            return [];
        }

        return collect(range(0, $monthStart->diffInDays($lastDate)))
            ->map(fn (int $offset) => $monthStart->copy()->addDays($offset))
            ->all();
    }

    /*
     * 트레이너 가능시간 (07). Figma 날짜 5월 12일(월)의 주를 시더를 돌린 주로 옮기고, 시각은 Figma 칸 자리 그대로다.
     * 매주 가능시간은 이번 주 그 요일에 시작해 이번 주 월요일 + 49일(가능시간 등록 시트 예시 6월 30일)에 끝난다.
     * 이지원 마감 칸 수업도 여기서 만든다 (목 11:00 은 이지훈 무료 체험 수업이라 createPtBookings 가 만든다)
     */
    public function createAvailabilities()
    {
        $gangnam = $this->centers['강남점'];
        $monday = Weekday::getMonday(today());
        $weeklyEndedOn = $monday->copy()->addDays(49);

        foreach (self::KIM_MINSU_AVAILABILITIES as [$day, $startTime, $endTime]) {
            $this->createAvailability('김민수', $gangnam, $day, $startTime, $endTime, AvailabilityRepeat::WEEKLY, Weekday::getDateInWeek($day, today()), $weeklyEndedOn);
        }

        // 등록 완료 모달 "5월 15일 (목) 17:00-21:00"
        $thursday = Weekday::getDateInWeek(Weekday::THU, today());
        $this->createAvailability('김민수', $gangnam, Weekday::THU, '17:00', '21:00', AvailabilityRepeat::THIS_WEEK, $thursday, $thursday);

        // 분기 확인용 (화면 값 아님): 이번 주에 열리는 격주, 강남점 화면에 안 보이는 짐무드 선릉점 가능시간, 지난주에 끝난 가능시간
        $sunday = Weekday::getDateInWeek(Weekday::SUN, today());
        $this->createAvailability('김민수', $gangnam, Weekday::SUN, '10:00', '14:00', AvailabilityRepeat::BIWEEKLY, $sunday, $weeklyEndedOn);
        $this->createAvailability('김민수', $this->centers['짐무드 선릉점'], Weekday::SUN, '15:00', '18:00', AvailabilityRepeat::WEEKLY, $sunday, $weeklyEndedOn);
        $this->createAvailability('김민수', $gangnam, Weekday::MON, '18:00', '20:00', AvailabilityRepeat::WEEKLY, $monday->copy()->subWeeks(5), $monday->copy()->subWeek());

        foreach (self::LEE_JIWON_AVAILABILITIES as [$day, $startTime, $endTime]) {
            $this->createAvailability('이지원', $gangnam, $day, $startTime, $endTime, AvailabilityRepeat::WEEKLY, Weekday::getDateInWeek($day, today()), $weeklyEndedOn);
        }

        $this->createLeeJiwonWeekLessons();

        return $this;
    }

    /*
     * PT 예약 신청 (07). 회원 이지훈 신청내역 Figma 카드 3장, 트레이너 김민수 PT 예약 신청 목록(응답 대기 2건, 응답 완료 1건)과 분기 확인용 신청.
     * 대기 신청은 수락을 해 볼 수 있게 지금 이후의 빈 시간에 두고, 신청, 응답, 취소 시각은 시더를 돌린 시각보다 앞이다
     */
    public function createPtBookings()
    {
        $gangnam = $this->centers['강남점'];
        $leeJihoon = $this->centerUsers['이지훈'];
        $kimMinsu = $this->trainers['김민수'];
        $today = today();

        // 신청내역 "PT 1회권 / 김민수 트레이너 / 5월 14일 (수) 19:00" 대기 카드. 화면 날짜 5월 12일(월)의 모레다
        $requestedAt = $today->copy()->addDays(2)->setTime(19, 0);
        $requestedRange = [$requestedAt->format('Y-m-d H:i:s'), $requestedAt->copy()->addHour()->format('Y-m-d H:i:s')];

        /*
         * PT 예약 신청 목록 응답 대기 둘째 건: 이지훈 다회권 "여름맞이 특가 PT 30회권", 오늘 신청 (요청 상세 회차 확인).
         * 자정 직후라 신청 시각이 같아져도 1회권 신청이 첫 건이 되게(최근 신청 순, 같으면 나중에 만든 행) 먼저 만든다
         */
        $summerTicket = $leeJihoon->ptTickets()->where('name', '여름맞이 특가 PT 30회권')->firstOrFail();
        $this->createPtBooking($leeJihoon, '김민수', $this->findFreeSlot($kimMinsu, $gangnam, $leeJihoon, [$requestedRange]), [
            'pt_ticket_id' => $summerTicket->id,
            'product_name' => $summerTicket->name,
            'created_at' => now()->subMinutes(90)->max($today),
        ]);

        // PT 예약 신청 목록 응답 대기 첫 건과 요청 상세 값 (운동목적 다이어트, 운동 방법 학습, 요청 사항). 방금 전 신청했다
        $this->createPtBooking($leeJihoon, '김민수', $requestedAt, [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => 'PT 1회권',
            'purposes' => [PtPurpose::DIET, PtPurpose::EXERCISE_LEARNING],
            'description' => '오늘 무릎이 조금 아파요. 하체 강도 조절 부탁드립니다.',
            'created_at' => now()->subMinute()->max($today),
        ]);

        // PT 예약 신청 목록 응답 완료 "반려". 오늘 신청해 오늘 반려했고, 같은 시각으로 다시 신청한 것이 위 대기 카드다
        $this->createPtBooking($leeJihoon, '김민수', $requestedAt, [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => 'PT 1회권',
            'status' => PtBookingStatus::REJECTED,
            'created_at' => now()->subHours(3)->max($today),
            'responded_at' => now()->subHours(2)->max($today),
        ]);

        // 신청내역 "PT 무료 체험 / 이지원 트레이너 / 5월 15일 (목) 11:00" 승인 카드. 무료 체험 상품으로 만든 이용권과 1회차 수업이 있다
        $this->createAcceptedTrialBooking($leeJihoon, Weekday::getDateInWeek(Weekday::THU, today())->setTime(11, 0));

        // 신청내역 "PT 상담 / 박서연 트레이너 / 5월 10일 (토) 10:00" 반려 카드. 화면 날짜 5월 12일(월)의 지난주 토요일이다
        $consultedAt = Weekday::getMonday(today())->subDays(2)->setTime(10, 0);
        $this->createPtBooking($leeJihoon, '박서연', $consultedAt, [
            'pt_product_id' => $this->ptProducts['PT 상담']->id,
            'product_name' => 'PT 상담',
            'status' => PtBookingStatus::REJECTED,
            'created_at' => $consultedAt->copy()->subDays(3),
            'responded_at' => $consultedAt->copy()->subDays(2),
        ]);

        /*
         * 분기 확인용 (화면 값 아님)
         *   박지영 대기 신청: 다른 회원 대기 신청이 시간 칸을 막는다. 어제 신청해 응답 대기 목록에서 Figma 두 건 뒤에 온다
         *   이지훈 취소 신청: 취소한 시각은 다시 열린다
         *   이지훈 시각이 지난 대기 신청: 응답 대기에서 빠지고 수락이 막힌다 (신청내역에는 대기로 남는다)
         *   이지훈 짐무드 선릉점 대기 신청: 강남점 목록과 강남점 신청내역에 나오지 않는다
         */
        $parkJiyoung = $this->centerUsers['박지영'];
        $this->createPtBooking($parkJiyoung, '김민수', $this->findFreeSlot($kimMinsu, $gangnam, $parkJiyoung, [$requestedRange]), [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => '1회 PT권',
            'created_at' => now()->subDay(),
        ]);

        $this->createPtBooking($leeJihoon, '김민수', $this->findFreeSlot($kimMinsu, $gangnam, $leeJihoon, [$requestedRange]), [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => '1회 PT권',
            'status' => PtBookingStatus::CANCELED,
            'created_at' => now()->subDay(),
            'canceled_at' => now()->subHours(20),
        ]);

        $pastAt = $today->copy()->subDay()->setTime(10, 0);
        $this->createPtBooking($leeJihoon, '김민수', $pastAt, [
            'pt_ticket_id' => $summerTicket->id,
            'product_name' => $summerTicket->name,
            'created_at' => $pastAt->copy()->subDay(),
        ]);

        $seolleung = $this->centers['짐무드 선릉점'];
        $seolleungLeeJihoon = CenterUser::factory()->create([
            'center_id' => $seolleung->id,
            'user_id' => $leeJihoon->user_id,
            'joined_on' => $today->copy()->subDays(30)->toDateString(),
            'linked_at' => now()->subDays(30),
        ]);
        $this->createPtBooking($seolleungLeeJihoon, '김민수', $this->findFreeSlot($kimMinsu, $seolleung, $seolleungLeeJihoon), [
            'pt_product_id' => $this->ptProducts['선릉점 PT 10회']->id,
            'product_name' => '선릉점 PT 10회',
            'created_at' => now()->subDay(),
        ]);

        return $this;
    }

    /*
     * 회원 상담 신청 (05). 강남점 12건은 대표 분류 탭 Figma 건수(전체 12, 미응답 2, 회원권등록 4, PT 등록 8)에 맞추고,
     * 최신순 첫 5건은 대시보드 상담 카드 Figma 행 그대로다 (CONSULTATION_DASHBOARD_ROWS). 캘린더 Figma 칸은 이번 주 월요일, 목요일이다 (JUNG_TAEWOO_CALENDAR_VISITS).
     * 시간 칸을 차지하는 미응답, 수락 상담은 같은 시에 겹치지 않게 정한 시각에 둔다 (방문 시각이 따로 없는 행은 캘린더 칸과 다른 시).
     * 신청은 방문보다 앞이고 처리는 신청 한 시간 뒤라 수락은 방문 전이다. 이번 주 월요일, 목요일 방문은 돌린 요일에 따라 지났을 수 있어 신청을 방문 하루 전보다 늦게 두지 않는다 (그래서 신청 "어제" 는 월요일에 돌릴 때만 맞는다).
     * 상담이 없는 회원 이지훈은 회원앱에서 바로 신청해 볼 수 있다.
     * 역삼점(대표 박지훈이 헬스장 바꾸기로 본다)은 분기 확인용으로 방문 시간이 지난 미응답 상담(수락이 막힌다)과 탈퇴한 회원의 미응답 상담(이름이 보인다)을 둔다
     */
    public function createConsultations()
    {
        $today = today();
        $rejectReason = '해당 시간에는 상담할 수 있는 직원이 없어요. 다른 시간으로 다시 신청해 주세요.';

        // 최신순 뒤쪽 행부터 만든다. 자정 직후처럼 신청 시각이 같아져도 목록(신청 시각, id 역순)에서 나중에 만든 행이 위다
        $lastWeekVisitedAt = $today->copy()->subWeek()->setTime(13, 0);
        $this->createConsultation('김민지', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, $lastWeekVisitedAt, $lastWeekVisitedAt->copy()->subDay());

        $this->createConsultation('최유진', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.', ConsultationPurpose::PT, ConsultationStatus::REJECTED, $today->copy()->addDay()->setTimeFromTimeString(self::REJECTED_CONSULTATION_TIME), now()->subDays(2), $rejectReason);

        foreach (array_reverse(self::JUNG_TAEWOO_CALENDAR_VISITS, true) as $index => [$day, $time, $description]) {
            $visitedAt = Weekday::getDateInWeek($day, $today)->setTimeFromTimeString($time);
            $createdAt = now()->subDay()->subMinutes(30 + $index * 10)->min($visitedAt->copy()->subDay());

            $this->createConsultation('정태우', $description, ConsultationPurpose::MEMBERSHIP, ConsultationStatus::ACCEPTED, $visitedAt, $createdAt);
        }

        // 목록 Figma 정태우 5행 가운데 반려 1건 (회원권등록 3건과 대시보드 카드 정태우 행이 나머지 4건이다)
        $this->createConsultation('정태우', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.', ConsultationPurpose::PT, ConsultationStatus::REJECTED, $today->copy()->addDay()->setTime(9, 0), now()->subDay()->subMinutes(20), $rejectReason);

        $createdAts = self::getConsultationDashboardCreatedAts();

        foreach (array_reverse(self::CONSULTATION_DASHBOARD_ROWS, true) as $index => [$userName, $description, $purpose, $status, $visitDays, $time]) {
            $this->createConsultation($userName, $description, $purpose, $status, $today->copy()->addDays($visitDays)->setTimeFromTimeString($time), $createdAts[$index]);
        }

        $this->createYeoksamConsultations();

        return $this;
    }

    // 대시보드 상담 카드 5행의 신청 시각 (30분 전, 2시간 전, 3시간 전, 어제, 어제). 마지막 행은 자정 직후에 돌려도 어제로 남게 어제 0시보다 앞으로 가지 않는다
    public static function getConsultationDashboardCreatedAts(): array
    {
        return [
            now()->subMinutes(30),
            now()->subHours(2),
            now()->subHours(3),
            now()->subDay(),
            now()->subDay()->subMinutes(10)->max(today()->subDay()),
        ];
    }

    /*
     * 역삼점 분기 확인용 상담 (화면 값 아님). 서지안의 어제 10:00 미응답 상담과 00 시더의 3일 전 탈퇴한 회원의 미응답 상담이다.
     * 탈퇴한 회원은 탈퇴 전에 신청했고 방문은 신청 7일 안이라 방문 시각도 지났다. 탈퇴한 회원 계정의 지금 센터(00 시더 값)는 바꾸지 않는다
     */
    private function createYeoksamConsultations(): void
    {
        $yeoksam = $this->centers['역삼점'];

        $seoJian = CenterUser::factory()->create([
            'center_id' => $yeoksam->id,
            'user_id' => User::factory()->create(['name' => '서지안', 'contact' => $this->nextContact(), 'center_id' => $yeoksam->id])->id,
            'joined_on' => today()->subDays(30)->toDateString(),
            'linked_at' => now()->subDays(30),
        ]);
        $visitedAt = today()->subDay()->setTime(10, 0);
        $this->createCenterUserConsultation($seoJian, '주말 오전에도 상담 받을 수 있나요?', ConsultationPurpose::MEMBERSHIP, ConsultationStatus::PENDING, $visitedAt, $visitedAt->copy()->subDay());

        $withdrawnUser = User::onlyTrashed()->where('contact', '01000000010')->firstOrFail();
        $withdrawnAt = Carbon::parse($withdrawnUser->deleted_at);
        $withdrawnCenterUser = CenterUser::factory()->create([
            'center_id' => $yeoksam->id,
            'user_id' => $withdrawnUser->id,
            'joined_on' => $withdrawnAt->copy()->subDays(60)->toDateString(),
            'linked_at' => $withdrawnAt->copy()->subDays(60),
        ]);
        $visitedAt = $withdrawnAt->copy()->subDays(2)->setTime(10, 0);
        $this->createCenterUserConsultation($withdrawnCenterUser, '회원권 연장 상담 받고 싶어요.', ConsultationPurpose::MEMBERSHIP, ConsultationStatus::PENDING, $visitedAt, $visitedAt->copy()->subDay());
    }

    // 강남점 회원의 상담 신청. 처리한 상담은 신청 한 시간 뒤에 처리했다
    private function createConsultation(string $userName, string $description, string $purpose, string $status, Carbon $visitedAt, Carbon $createdAt, ?string $rejectReason = null): Consultation
    {
        return $this->createCenterUserConsultation($this->centerUsers[$userName], $description, $purpose, $status, $visitedAt, $createdAt, $rejectReason);
    }

    private function createCenterUserConsultation(CenterUser $centerUser, string $description, string $purpose, string $status, Carbon $visitedAt, Carbon $createdAt, ?string $rejectReason = null): Consultation
    {
        $answeredAt = $status === ConsultationStatus::PENDING ? null : $createdAt->copy()->addHour();

        return Consultation::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'purpose' => $purpose,
            'visited_at' => $visitedAt->format('Y-m-d H:i:s'),
            'description' => $description,
            'status' => $status,
            'reject_reason' => $rejectReason,
            'answered_at' => $answeredAt?->format('Y-m-d H:i:s'),
            'created_at' => $createdAt,
            'updated_at' => $answeredAt ?? $createdAt,
        ]);
    }

    /*
     * 회원 문의 (14). 이지훈 문의내역 3건(답변완료 2, 확인중 1. 확인중은 익명 문의)과 강남점 대표 문의 패널 5건(모두 미응답, 정태우 문의에 사진 1장)은 화면 문구 그대로다.
     * 패널 5건이 강남점 목록 첫 5행이라 이지훈 문의는 그보다 앞서 접수했다. 그래서 강남점 미응답은 패널 5건에 이지훈의 익명 문의를 더해 6건이다.
     * 헬스장변경 시트(최근 이용 헬스장)는 이지훈과 이어진 명부 행이 있는 센터라 바디핏 역삼, 코어짐 선릉, PT스튜디오 25 에 행을 더한다.
     * 세 행은 강남점보다 먼저 가입해 시트에서 강남점 뒤에 오고, 07 시더의 짐무드 선릉점 행(30일 전 가입)이 강남점 다음에 끼어 시트는 5곳이다.
     * 답변한 문의의 답변 알림은 15 알림 시더의 칩 개수가 바뀌지 않게 넣지 않는다
     */
    public function createInquiries()
    {
        $leeJihoon = $this->centerUsers['이지훈'];

        foreach (self::LEE_JIHOON_PAST_CENTERS as $centerName => $joinedDaysAgo) {
            CenterUser::factory()->create([
                'center_id' => $this->centers[$centerName]->id,
                'user_id' => $leeJihoon->user_id,
                'joined_on' => today()->subDays($joinedDaysAgo)->toDateString(),
                'linked_at' => now()->subDays($joinedDaysAgo),
            ]);
        }

        // 최신순 뒤쪽 행부터 만든다 (목록은 접수 시각, id 역순이다)
        foreach (array_reverse(self::LEE_JIHOON_INQUIRIES) as [$type, $title, $description, $createdDaysAgo, $createdTime, $isAnonymous, $answer, $answeredDaysAgo, $answeredTime]) {
            $answeredAt = $answer === null ? null : today()->subDays($answeredDaysAgo)->setTimeFromTimeString($answeredTime);

            $this->createInquiry($leeJihoon, $type, $title, $description, today()->subDays($createdDaysAgo)->setTimeFromTimeString($createdTime), [
                'is_anonymous' => $isAnonymous,
                'answer' => $answer,
                'answered_at' => $answeredAt?->format('Y-m-d H:i:s'),
                'updated_at' => $answeredAt,
            ]);
        }

        $createdAts = self::getInquiryPanelCreatedAts();

        foreach (array_reverse(self::INQUIRY_PANEL_ROWS, true) as $index => [$userName, $type, $title, $description]) {
            $inquiry = $this->createInquiry($this->centerUsers[$userName], $type, $title, $description, $createdAts[$index]);

            if ($userName === self::INQUIRY_PHOTO_USER) {
                $this->attachImage($inquiry, 'photo_imgs', 'images/base8.jpg');
            }
        }

        return $this;
    }

    // 대표 문의 패널 5행의 접수 시각 (30분 전, 2시간 전, 3시간 전, 어제 20:41, 어제). 정태우 행은 상세 "5월 19일 20:41 접수"(대시보드 05.20 기준 어제)다
    public static function getInquiryPanelCreatedAts(): array
    {
        return [
            now()->subMinutes(30),
            now()->subHours(2),
            now()->subHours(3),
            today()->subDay()->setTime(20, 41),
            today()->subDay()->setTime(15, 30),
        ];
    }

    // 명부 행의 문의. 답변 시각을 넘기지 않으면 미응답이다
    private function createInquiry(CenterUser $centerUser, string $type, string $title, string $description, Carbon $createdAt, array $attributes = []): Inquiry
    {
        return Inquiry::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'type' => $type,
            'title' => $title,
            'description' => $description,
            ...$attributes,
            'created_at' => $createdAt,
            'updated_at' => $attributes['updated_at'] ?? $createdAt,
        ]);
    }

    /*
     * 트레이너 프로필 (06). 년차, 전문분야, 소개는 트레이너 전체 탐색, 검색 결과, 프로필 화면 값 그대로이고 년차는 시더를 돌린 해 기준 시작한 해로 넣는다.
     * 박정호, 김재현, 노수민 등 나머지는 가입하고 아직 고치지 않은 빈 프로필이다 (트레이너 계정을 만들 때 같이 생겼다).
     * 이지원, 박민수, 최서연, 김태성의 전문분야는 화면 값이 아니라 분야 칩과 검색필터 확인용이다
     */
    public function createTrainerProfiles()
    {
        $profiles = [
            '김민수' => [
                'specialties' => [TrainerSpecialty::REHAB],
                'one_line_introduction' => '튼튼한 하체를 만들어드릴게요',
                'introduction' => '8년차 트레이너 김민수입니다. 하체 재활과 통증 케어를 전문으로 합니다. 서울대학교 체육교육과 졸업 후 NSCA-CSCS 자격을 취득했고, 정형외과 운동치료실에서 4년간 근무했습니다.',
            ],
            '이지원' => ['specialties' => [TrainerSpecialty::DIET]],
            '박민수' => ['specialties' => [TrainerSpecialty::BODY_PROFILE]],
            '최서연' => ['specialties' => [TrainerSpecialty::DIET, TrainerSpecialty::BODY_PROFILE]],
            '도현' => ['specialties' => [TrainerSpecialty::STRETCHING_YOGA]],
            '김태성' => ['specialties' => [TrainerSpecialty::CROSSFIT]],
        ];

        foreach (self::TRAINER_CAREER_YEARS as $name => $careerYears) {
            $this->trainers[$name]->trainerProfile->update([
                'career_started_year' => TrainerProfile::toCareerStartedYear($careerYears),
                ...($profiles[$name] ?? []),
            ]);
        }

        // 트레이너 카드 대표 사진. 도현은 대표 사진이 없어 이름 첫 글자 칸으로 그린다 (카드 Content 25)
        foreach (['김민수' => 1, '이지원' => 2, '박민수' => 3, '최서연' => 4] as $name => $photoNumber) {
            $this->attachImage($this->trainers[$name], 'img', "images/user-trainers/trainer_photo_{$photoNumber}.png");
        }

        // 김민수 사진 칸 5장 (사진 카드 순서 뱃지 "1 / 5")
        $kimMinsuProfile = $this->trainers['김민수']->trainerProfile;
        foreach (range(1, 5) as $photoNumber) {
            $this->attachImage($kimMinsuProfile, 'photo_imgs', 'images/user-trainer-profile/trainer_photo.png');
        }

        // 자격증 시트 값. 내 프로필 카드는 연도를 2017, 2018 로 그렸지만 발행처까지 있는 시트 값을 따른다
        TrainerCertificate::factory()->create([
            'trainer_profile_id' => $kimMinsuProfile->id,
            'name' => '생활스포츠지도사 2급',
            'issuer' => '문화체육관광부',
            'acquired_year' => 2018,
            'verified_at' => now()->subDays(30)->format('Y-m-d H:i:s'),
        ]);
        TrainerCertificate::factory()->create([
            'trainer_profile_id' => $kimMinsuProfile->id,
            'name' => 'NSCA-CSCS',
            'issuer' => 'NSCA',
            'acquired_year' => 2019,
        ]);

        return $this;
    }

    /*
     * 16 마이 "총 PT 42" 를 채우는 이지훈의 지난 PT 이용권. 앞 단계가 만든 이지훈 완료 수업은 지금 이용권(김민수) 10회에
     * 이번 주 목요일 이지원 무료 체험이 시더를 돌린 시각에 끝났으면 1회가 더해져 날짜에 따라 다르다. 모자란 수(31 또는 32)만큼 수업을 모두 마친 이용권 하나로 채운다.
     * 설계서는 지난 PT 30회권이지만 지금 이용권 완료가 설계서 12회가 아닌 10회(트레이너 홈 "11회차", 회원 상세 "11번째")라 횟수를 모자란 수로 정했다.
     * 담당은 지금 퇴사한 조현우다: 김민수와 완료한 수업이 늘지 않아 회원 상세 "11번째", PT 내역이 그대로이고, 퇴사한 트레이너라 회원앱 등록한 트레이너와 트레이너 탐색에 나오지 않는다.
     * 수업은 지금 이용권 시작 1주 전 19:00 부터 사흘 간격으로 거슬러 올라가 이지훈의 다른 수업과 겹치지 않고, 이용권을 산 날이 지난달 1일보다 앞이라
     * 03 대시보드 PT 등록 건수, 10 정산에 들지 않는다. 결제는 남기지 않는다 (리뷰를 채운 이용권과 같다)
     */
    public function createLeeJihoonPastPtTicket()
    {
        $leeJihoon = $this->centerUsers['이지훈'];
        $lessonCount = self::LEE_JIHOON_COMPLETED_LESSON_COUNT - $leeJihoon->lessons()->where('status', LessonStatus::COMPLETED)->count();

        if ($lessonCount < 1) {
            return $this;
        }

        $summerTicket = $leeJihoon->ptTickets()->where('name', '여름맞이 특가 PT 30회권')->firstOrFail();
        $lastStartedAt = Carbon::parse($summerTicket->started_on)->subWeek()->setTime(19, 0);
        $startedAts = collect(range($lessonCount - 1, 0))->map(fn (int $order) => $lastStartedAt->copy()->subDays($order * 3));

        $ticket = $this->createUsedUpPtTicket('이지훈', self::LEE_JIHOON_PAST_TRAINER, $startedAts->first(), $startedAts->last(), $lessonCount);
        $startedAts->each(fn (Carbon $startedAt, int $index) => $this->createLesson($ticket, $index + 1, $startedAt, LessonStatus::COMPLETED));

        return $this;
    }

    /*
     * 트레이너와 회원 연결 시각이 그 연결의 첫 수업(CANCELED 제외)보다 늦지 않게 맞춘다. 연결은 그 쌍의 첫 이용권(createPtTicket)으로 생기는데,
     * 이용권과 수업을 만드는 단계가 나뉘어 있어 앞 단계 이용권의 연결 시각(09:00)이 뒤 단계가 더 이른 날짜에 둔 수업보다 늦게 남는다.
     *   07 이번 주 일정 이용권(이번 주 월요일 2주 전)으로 이어진 뒤 10 정산 이용권과 이번달 1일 06:00 부터 수업이 생긴다
     *   10 결제 표의 1회 PT 는 이용권 시작일 연결 09:00 보다 이른 시각에 수업을 마쳤다 (문지호, 정도윤)
     * 늦은 연결만 그 쌍의 가장 이른 이용권 시작일 0시로 당긴다. 다른 연결 시각은 그대로다
     */
    public function alignTrainerUserLinkedAt()
    {
        $pairKey = fn (BaseModel $row) => "{$row->trainer_id}|{$row->center_user_id}";
        $firstStartedAts = Lesson::query()
            ->where('status', '!=', LessonStatus::CANCELED)
            ->groupBy('trainer_id', 'center_user_id')
            ->selectRaw('trainer_id, center_user_id, min(scheduled_started_at) as first_started_at')
            ->get()
            ->mapWithKeys(fn (Lesson $lesson) => [$pairKey($lesson) => $lesson->first_started_at]);
        $firstTicketOns = PtTicket::withTrashed()
            ->groupBy('trainer_id', 'center_user_id')
            ->selectRaw('trainer_id, center_user_id, min(started_on) as first_started_on')
            ->get()
            ->mapWithKeys(fn (PtTicket $ptTicket) => [$pairKey($ptTicket) => $ptTicket->first_started_on]);

        TrainerUser::query()->get()->each(function (TrainerUser $trainerUser) use ($pairKey, $firstStartedAts, $firstTicketOns) {
            $firstStartedAt = $firstStartedAts[$pairKey($trainerUser)] ?? null;

            if ($firstStartedAt !== null && $trainerUser->created_at->format('Y-m-d H:i:s') > $firstStartedAt) {
                $linkedAt = Carbon::parse($firstTicketOns[$pairKey($trainerUser)])->startOfDay();
                $trainerUser->update(['created_at' => $linkedAt, 'updated_at' => $linkedAt]);
            }
        });

        return $this;
    }

    /*
     * 트레이너 회원 상세, 대표 회원별 정보의 이지훈 코칭 메모 (11). Figma "마지막 수정 5월 9일" 은 PT 내역 둘째 카드(5월 9일 수업)의 날이라
     * 김민수와의 완료 수업 중 둘째로 최근인 수업이 끝난 뒤에 고쳤다. 다른 회원은 메모가 없다 (빈 모습 확인)
     */
    public function createCoachingMemos()
    {
        $leeJihoon = $this->centerUsers['이지훈'];
        $kimMinsu = $this->trainers['김민수'];

        $secondLastLesson = Lesson::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('center_user_id', $leeJihoon->id)
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->skip(1)
            ->firstOrFail();

        TrainerUser::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('center_user_id', $leeJihoon->id)
            ->sole()
            ->update([
                'coaching_memo' => self::LEE_JIHOON_COACHING_MEMO,
                'memo_updated_at' => Carbon::parse($secondLastLesson->ended_at)->addMinutes(10)->min(now())->format('Y-m-d H:i:s'),
            ]);

        return $this;
    }

    /*
     * 대표 대시보드 KPI 카드의 PT 등록 건수, 일일 앱 출석 회원수, 응답 대기 요청 (03, 처음 기간 이번달 1일 ~ 오늘)과 대표 회원 표 상태 탭 (11, OWNER_BOARD_STATUS_COUNTS).
     * 앞 단계가 만든 강남점 이용권, 출석 가운데 두 기간(이번 기간, 비교 기간)과 두 날(오늘, 비교 날)에 드는 수를 세고 모자란 만큼 앱 회원(createAppUsers)에게 더한다.
     *   상태 탭: 화면 예시 회원이 채우지 못한 만료, 만료 임박, 휴면 수만큼 앱 회원을 뒤 차례부터 고르고 나머지 앱 회원은 이용중이다
     *   이용권: 만료 회원이 아니면 처음 산 PT 10회(수업, 결제 없음)가 하나씩 있다. 앞 차례부터 비교 기간 수만큼은 그 기간 날마다 06:00 부터 샀고,
     *     나머지는 지난달 1일보다 10 ~ 69일 앞에 샀다 (두 기간 밖이라 KPI 에 들지 않는다). 만료 임박 회원의 이용권은 오늘부터 7일 안에 끝난다.
     *     이번 기간 이용권은 이용중, 휴면 회원이 이번달 1일 0시부터 지금 사이에 한 번 더 산 재등록이다. 담당은 APP_USER_TRAINERS 를 차례로 고르고 처음 산 때 이어진다
     *   출석: 이용중 회원 가운데 오늘 출석 수만큼 오늘(06:00 부터 지금 사이, 그 전에 돌리면 0시부터) 나왔고 나머지는 1 ~ 13일 전(KPI 가 세지 않는 날)에 나왔다.
     *     비교 날 앞에 이어진 회원 가운데 비교 날 출석 수만큼 비교 날 20:00 에 나왔다. 출석은 모두 처음 산 이용권 기간 안이고 가입일, 앱 연결 뒤다
     *   문의: 비교 날에 미응답이었고 그 뒤 답변한 문의(DASHBOARD_ANSWERED_INQUIRIES)로 지난달 대비를 맞춘다. 답변 알림은 15 알림 칩 개수가 바뀌지 않게 넣지 않는다
     * 수백 행이라 한 번에 넣는다
     */
    public function createDashboardKpis()
    {
        $gangnam = $this->centers['강남점'];
        $monthStart = today()->startOfMonth();
        $previousMonthStart = $monthStart->copy()->subMonthNoOverflow();
        $comparedOn = today()->subMonthNoOverflow();

        $previousTicketCount = self::DASHBOARD_PREVIOUS_PT_TICKET_COUNT - PtTicket::countCreatedWithin($gangnam->id, $previousMonthStart->toDateString(), $comparedOn->toDateString());
        $ticketCount = self::DASHBOARD_PT_TICKET_COUNT - PtTicket::countCreatedWithin($gangnam->id, $monthStart->toDateString(), today()->toDateString());
        $todayCount = self::DASHBOARD_CHECK_IN_COUNT - CheckIn::countOn($gangnam->id, today()->toDateString());
        $previousCount = self::DASHBOARD_PREVIOUS_CHECK_IN_COUNT - CheckIn::countOn($gangnam->id, $comparedOn->toDateString());

        if (min($previousTicketCount, $ticketCount, $todayCount, $previousCount) < 0) {
            throw new RuntimeException("대시보드 KPI 를 맞출 수 없습니다 (이용권 비교 기간 {$previousTicketCount}, 이번 기간 {$ticketCount}, 출석 오늘 {$todayCount}, 비교 날 {$previousCount}).");
        }

        // 화면 예시 회원(앱 회원이 아닌 명부 행)이 채우지 못한 상태 탭 인원
        $namedQuery = fn () => CenterUser::query()->where('center_id', $gangnam->id)->whereNotIn('id', [...$this->appUserIds, ...$this->laterAppUserIds]);
        $statusCounts = collect(self::OWNER_BOARD_STATUS_COUNTS)->map(fn (int $count, string $status) => max(0, $count - $namedQuery()->whereUserStatus($status)->count()))->all();

        // 오늘 수업이 있는 앱 회원(createDashboardTrainerLessons)은 이용중이다. 비교 날 앞에 이어진 나머지 회원의 뒤 차례부터 만료, 만료 임박, 휴면 회원을 고른다
        $lessonUserIds = array_slice($this->appUserIds, 0, $this->appUserTicketCount);
        $otherUserIds = array_slice($this->appUserIds, $this->appUserTicketCount);
        $reversedUserIds = array_reverse($otherUserIds);
        $expiredIds = array_slice($reversedUserIds, 0, $statusCounts[UserStatus::EXPIRED]);
        $expiringIds = array_slice($reversedUserIds, count($expiredIds), $statusCounts[UserStatus::EXPIRING]);
        $dormantIds = array_slice($reversedUserIds, count($expiredIds) + count($expiringIds), $statusCounts[UserStatus::DORMANT]);
        $activeIds = [...$this->laterAppUserIds, ...$lessonUserIds, ...array_values(array_diff($otherUserIds, $expiredIds, $expiringIds, $dormantIds))];
        $comparedUserIds = array_values(array_diff($this->appUserIds, $expiredIds));
        $firstTicketUserIds = array_values(array_diff([...$otherUserIds, ...$this->laterAppUserIds], $expiredIds));

        if ($previousTicketCount > count($firstTicketUserIds) || $todayCount > count($activeIds) || $previousCount > count($comparedUserIds)) {
            throw new RuntimeException('대시보드 KPI 를 채울 앱 회원이 모자랍니다.');
        }

        $previousDays = (int) $previousMonthStart->diffInDays($comparedOn) + 1;
        $expiringOrders = array_flip($expiringIds);
        $firstTickets = collect($firstTicketUserIds)->map(function (int $centerUserId, int $index) use ($previousTicketCount, $previousMonthStart, $previousDays, $expiringOrders) {
            $boughtAt = $index < $previousTicketCount
                ? $previousMonthStart->copy()->addDays($index % $previousDays)->setTime(6, 0)->addMinutes(intdiv($index, $previousDays))
                : $previousMonthStart->copy()->subDays(10 + $index % 60)->setTime(10, 0);
            $expiredOn = array_key_exists($centerUserId, $expiringOrders) ? today()->addDays($expiringOrders[$centerUserId] % 7) : null;

            return [$centerUserId, $boughtAt, $expiredOn];
        });
        $renewalUserIds = [...$activeIds, ...$dormantIds];
        $elapsedSeconds = (int) $monthStart->diffInSeconds(now());
        $renewalTickets = Collection::times($ticketCount, fn (int $number) => [
            $renewalUserIds[($number - 1) % count($renewalUserIds)],
            $monthStart->copy()->addSeconds(intdiv($elapsedSeconds * $number, $ticketCount + 1)),
            null,
        ]);
        $this->insertAppUserPtTickets([...$firstTickets, ...$renewalTickets]);

        $todayStartedAt = now()->gt(today()->setTime(6, 1)) ? today()->setTime(6, 0) : today();
        $todaySeconds = (int) $todayStartedAt->diffInSeconds(now());
        $this->insertAppUserCheckIns(array_slice($activeIds, 0, $todayCount), fn (int $index) => $todayStartedAt->copy()->addSeconds(intdiv($todaySeconds * ($index + 1), $todayCount + 1)));
        $this->insertAppUserCheckIns(array_slice($activeIds, $todayCount), fn (int $index) => today()->subDays(1 + $index % 13)->setTime(19, 0)->addSeconds(intdiv($index, 13) * 10));
        $this->insertAppUserCheckIns(array_slice($comparedUserIds, 0, $previousCount), fn (int $index) => $comparedOn->copy()->setTime(20, 0)->addSeconds($index * 5));

        foreach (array_reverse(self::DASHBOARD_ANSWERED_INQUIRIES) as [$userName, $type, $title, $description, $createdDaysAgo, $answer, $answeredDaysAgo]) {
            $answeredAt = today()->subDays($answeredDaysAgo)->setTime(11, 0);

            $this->createInquiry($this->centerUsers[$userName], $type, $title, $description, today()->subDays($createdDaysAgo)->setTime(20, 0), [
                'answer' => $answer,
                'answered_at' => $answeredAt->format('Y-m-d H:i:s'),
                'updated_at' => $answeredAt,
            ]);
        }

        $pendingChange = Inquiry::countPendingOf($gangnam->id, today()->endOfDay()) - Inquiry::countPendingOf($gangnam->id, $comparedOn->copy()->endOfDay());

        if ($pendingChange !== self::DASHBOARD_PENDING_INQUIRY_CHANGE) {
            throw new RuntimeException("대시보드 응답 대기 요청 지난달 대비가 {$pendingChange} 입니다.");
        }

        return $this;
    }

    /*
     * 앱 회원의 PT 10회 이용권 ([명부 행 id, 산 시각, 만료일]. createAppUserPtTicket 과 같은 값). 만료일을 주지 않으면 산 날부터 6개월이다.
     * 처음 산 회원은 그 시각에 담당 트레이너와 이어지고(TICKET) 다시 사면 같은 트레이너다
     */
    private function insertAppUserPtTickets(array $purchases): void
    {
        $gangnam = $this->centers['강남점'];
        $tickets = [];
        $trainerUsers = [];

        foreach ($purchases as [$centerUserId, $boughtAt, $expiredOn]) {
            $time = $boughtAt->format('Y-m-d H:i:s');

            if (!array_key_exists($centerUserId, $this->appUserTrainerIds)) {
                $this->appUserTrainerIds[$centerUserId] = $this->trainers[self::APP_USER_TRAINERS[count($this->appUserTrainerIds) % count(self::APP_USER_TRAINERS)]]->id;
                $trainerUsers[] = ['trainer_id' => $this->appUserTrainerIds[$centerUserId], 'center_user_id' => $centerUserId, 'source' => TrainerUserSource::TICKET, 'created_at' => $time, 'updated_at' => $time];
            }

            $tickets[] = [
                'center_id' => $gangnam->id,
                'center_user_id' => $centerUserId,
                'trainer_id' => $this->appUserTrainerIds[$centerUserId],
                'name' => 'PT 10회',
                'type' => PtProductType::NORMAL,
                'lesson_count' => 10,
                'lesson_minutes' => 60,
                'price' => 900000,
                'started_on' => $boughtAt->toDateString(),
                'expired_on' => ($expiredOn ?? $boughtAt->copy()->addMonths(6))->toDateString(),
                'created_at' => $time,
                'updated_at' => $time,
            ];
        }

        collect($tickets)->chunk(self::INSERT_CHUNK_SIZE)->each(fn (Collection $chunk) => PtTicket::query()->insert($chunk->values()->all()));
        collect($trainerUsers)->chunk(self::INSERT_CHUNK_SIZE)->each(fn (Collection $chunk) => TrainerUser::query()->insert($chunk->values()->all()));
    }

    // 앱 회원 출석 (회원마다 그날 한 번). 입장 시각은 $getCheckedInAt(순서) 이고 80분 뒤 퇴장했다. 퇴장 시각이 아직 오지 않았으면 퇴장 전이다
    private function insertAppUserCheckIns(array $centerUserIds, callable $getCheckedInAt): void
    {
        $gangnam = $this->centers['강남점'];

        collect($centerUserIds)
            ->map(function (int $centerUserId, int $index) use ($gangnam, $getCheckedInAt) {
                $checkedInAt = $getCheckedInAt($index);
                $checkedOutAt = $checkedInAt->copy()->addMinutes(80);
                $hasLeft = $checkedOutAt->lt(now());

                return [
                    'center_id' => $gangnam->id,
                    'center_user_id' => $centerUserId,
                    'checked_in_at' => $checkedInAt->format('Y-m-d H:i:s'),
                    'checked_out_at' => $hasLeft ? $checkedOutAt->format('Y-m-d H:i:s') : null,
                    'checked_in_on' => $checkedInAt->toDateString(),
                    'created_at' => $checkedInAt->format('Y-m-d H:i:s'),
                    'updated_at' => ($hasLeft ? $checkedOutAt : $checkedInAt)->format('Y-m-d H:i:s'),
                ];
            })
            ->chunk(self::INSERT_CHUNK_SIZE)
            ->each(fn (Collection $chunk) => CheckIn::query()->insert($chunk->values()->all()));
    }

    /*
     * 리뷰 (06). 리뷰마다 그 트레이너의 완료 수업이 하나씩 있다 (lesson_id unique).
     * 화면 문구 리뷰 가운데 이지훈 둘, 박지영, 박민지는 이미 있는 그 회원의 김민수 완료 수업에 단다 (그 회원의 이용권, 수업을 더하지 않는다).
     * 나머지는 리뷰를 채울 완료 수업(REVIEW_LESSON_USERS)에 단다. 그 수업과 이용권은 지난달 1일보다 앞이라
     * 03 대시보드 지난달 대비 PT 등록 수, 이번달 PT 현황(정산), 이번 주 일정, 오늘 일정, 화면 문구 리뷰보다 앞이다.
     * 화면 문구가 아닌 리뷰는 팩토리 값이고 수가 많아 한 번에 넣는다
     */
    public function createReviews()
    {
        $screenRepliedCount = $this->createKimMinsuScreenReviewsOnExistingLessons();
        $existingLessonReviewCount = Review::query()->count();

        $lessonCounts = [...self::TRAINER_REVIEW_COUNTS, '김민수' => self::TRAINER_REVIEW_COUNTS['김민수'] - $existingLessonReviewCount];
        $reviewLessons = $this->createReviewLessons($lessonCounts);
        $lessonsOf = fn (string $trainerName) => $reviewLessons->where('trainer_id', $this->trainers[$trainerName]->id)->values();

        // 이도윤 8회차, 3일 전: 회원 프로필, 리뷰 전체보기 첫 카드 ("이○○ PT 8회차")
        $kimMinsuLessons = $lessonsOf('김민수');
        $leeDoyoonLesson = $kimMinsuLessons->where('center_user_id', $this->centerUsers['이도윤']->id)->firstWhere('round', 8);
        $this->createScreenReview($leeDoyoonLesson, now()->subDays(3), self::LEE_DOYOON_REVIEW, LessonSatisfaction::LIKE, self::LEE_DOYOON_REVIEW_KEYWORDS);

        $kimMinsuFillerLessons = $kimMinsuLessons->reject(fn (Lesson $lesson) => $lesson->id === $leeDoyoonLesson->id)->values();
        $reviewRows = $this->makeReviewRows('김민수', $kimMinsuFillerLessons, fn (int $index) => self::getKimMinsuReviewAttributes($index, $screenRepliedCount));

        foreach (['이지원', '박민수', '최서연', '도현'] as $trainerName) {
            $reviewRows = $reviewRows->merge($this->makeReviewRows($trainerName, $lessonsOf($trainerName), fn (int $index) => self::getReviewAttributes($trainerName, $index)));
        }

        $reviewRows->chunk(50)->each(fn (Collection $chunk) => Review::query()->insert($chunk->values()->all()));

        return $this;
    }

    private function makeReviewRows(string $trainerName, Collection $lessons, callable $getAttributes): Collection
    {
        $userNames = collect($this->centerUsers)->map(fn (CenterUser $centerUser) => $centerUser->id)->flip();
        $likedCounts = [];

        return $lessons->map(function (Lesson $lesson, int $index) use ($trainerName, $getAttributes, $userNames, &$likedCounts) {
            $attributes = $getAttributes($index);
            $keywords = [];

            if ($attributes['satisfaction'] === LessonSatisfaction::LIKE) {
                $userKeywords = self::REVIEW_LESSON_KEYWORDS[$trainerName][$userNames[$lesson->center_user_id]];
                $likedCount = $likedCounts[$lesson->center_user_id] ?? 0;
                $keywords = [$userKeywords, [$userKeywords[0]], []][$likedCount % 3];
                $likedCounts[$lesson->center_user_id] = $likedCount + 1;
            }

            $row = $this->makeReviewRow($lesson, $index, $attributes);
            $this->rememberSatisfaction($lesson, $attributes['satisfaction'], $row['created_at'], $keywords);

            return $row;
        });
    }

    private function rememberSatisfaction(Lesson $lesson, ?string $satisfaction, string $respondedAt, array $keywords): void
    {
        if ($satisfaction === null) {
            return;
        }

        $this->reviewSatisfactions[$lesson->id] = [$satisfaction, $respondedAt, $keywords];
    }

    private function createReviewLessons(array $lessonCounts): Collection
    {
        $poolEnd = today()->startOfMonth()->subMonthNoOverflow();
        $candidateSlots = collect(range(1, 120))
            ->flatMap(fn (int $daysAgo) => collect(self::REVIEW_LESSON_HOURS)->map(fn (int $hour) => $poolEnd->copy()->subDays($daysAgo)->setTime($hour, 0)->format('Y-m-d H')))
            ->all();

        // 이미 있는 수업이 차지한 시각 ('Y-m-d H' => true). 트레이너별, 회원별로 둔다
        $trainerBusy = [];
        $userBusy = [];
        Lesson::query()
            ->where('status', '!=', LessonStatus::CANCELED)
            ->where('scheduled_started_at', '<', $poolEnd->format('Y-m-d H:i:s'))
            ->where('scheduled_ended_at', '>', $poolEnd->copy()->subDays(121)->format('Y-m-d H:i:s'))
            ->get(['trainer_id', 'center_user_id', 'scheduled_started_at', 'scheduled_ended_at'])
            ->each(function (Lesson $lesson) use (&$trainerBusy, &$userBusy) {
                $endedAt = Carbon::parse($lesson->scheduled_ended_at);

                for ($hour = Carbon::parse($lesson->scheduled_started_at)->startOfHour(); $hour->lt($endedAt); $hour->addHour()) {
                    $trainerBusy[$lesson->trainer_id][$hour->format('Y-m-d H')] = true;
                    $userBusy[$lesson->center_user_id][$hour->format('Y-m-d H')] = true;
                }
            });

        // 트레이너마다 회원을 돌아가며 최근 시각부터 채운다 ("트레이너 이름|회원 이름" => 시각 목록). 앞쪽 시각이 모두 찬 곳(pointer)부터 찾는다
        $slotsByPair = [];
        $pairDays = [];
        foreach (self::REVIEW_LESSON_USERS as $trainerName => $userNames) {
            $trainerId = $this->trainers[$trainerName]->id;
            $pointer = 0;

            for ($count = 0; $count < $lessonCounts[$trainerName]; $count++) {
                $userName = $userNames[$count % count($userNames)];
                $pair = "{$trainerName}|{$userName}";
                $centerUserId = $this->centerUsers[$userName]->id;

                for ($index = $pointer; ; $index++) {
                    $slot = $candidateSlots[$index] ?? throw new RuntimeException("{$trainerName} 트레이너 리뷰 수업을 둘 시각이 없습니다.");

                    if (isset($trainerBusy[$trainerId][$slot])) {
                        $pointer += $index === $pointer ? 1 : 0;

                        continue;
                    }

                    if (!isset($userBusy[$centerUserId][$slot]) && !isset($pairDays[$pair][substr($slot, 0, 10)])) {
                        break;
                    }
                }

                $trainerBusy[$trainerId][$slot] = true;
                $userBusy[$centerUserId][$slot] = true;
                $pairDays[$pair][substr($slot, 0, 10)] = true;
                $slotsByPair[$pair][] = $slot;
            }
        }

        $ticketIds = [];
        $lessonRows = [];
        foreach ($slotsByPair as $pair => $slots) {
            [$trainerName, $userName] = explode('|', $pair);
            $startedAts = collect($slots)->sort()->values()->map(fn (string $slot) => Carbon::createFromFormat('Y-m-d H', $slot)->startOfHour());
            $ticket = $this->createUsedUpPtTicket($userName, $trainerName, $startedAts->first(), $startedAts->last(), $startedAts->count());

            foreach ($startedAts as $index => $startedAt) {
                $lessonRows[] = [
                    'center_id' => $ticket->center_id,
                    'center_user_id' => $ticket->center_user_id,
                    'trainer_id' => $ticket->trainer_id,
                    'pt_ticket_id' => $ticket->id,
                    'pt_booking_id' => null,
                    'round' => $index + 1,
                    'scheduled_started_at' => $startedAt->format('Y-m-d H:i:s'),
                    'scheduled_ended_at' => $startedAt->copy()->addHour()->format('Y-m-d H:i:s'),
                    'started_at' => $startedAt->format('Y-m-d H:i:s'),
                    'ended_at' => $startedAt->copy()->addMinutes(self::COMPLETED_LESSON_MINUTES)->format('Y-m-d H:i:s'),
                    'status' => LessonStatus::COMPLETED,
                    'memo' => null,
                    'created_at' => $startedAt->format('Y-m-d H:i:s'),
                    'updated_at' => $startedAt->copy()->addMinutes(self::COMPLETED_LESSON_MINUTES)->format('Y-m-d H:i:s'),
                ];
            }

            $ticketIds[] = $ticket->id;
        }

        collect($lessonRows)->chunk(50)->each(fn (Collection $chunk) => Lesson::query()->insert($chunk->values()->all()));

        return Lesson::query()
            ->whereIn('pt_ticket_id', $ticketIds)
            ->orderBy('scheduled_started_at')
            ->orderBy('id')
            ->get();
    }

    /*
     * 그 회원의 그 트레이너 이용권 (리뷰를 채울 수업, 16 이지훈 지난 이용권). 횟수를 모두 써서(완료 수업 수 = 총 횟수) 살아 있는 이용권이 아니라 회원 상태, 지금 이용권, 예약 옵션이 바뀌지 않는다.
     * 그 트레이너와 아직 이어지지 않은 회원이라 첫 수업 날 0시에 이용권을 사고 PT 이용권 경로(TICKET)로 이어진다. 이미 이어져 있으면 연결 시각이 바뀌므로 멈춘다
     */
    private function createUsedUpPtTicket(string $userName, string $trainerName, Carbon $firstStartedAt, Carbon $lastStartedAt, int $lessonCount): PtTicket
    {
        $centerUser = $this->centerUsers[$userName];
        $trainer = $this->trainers[$trainerName];
        $boughtAt = $firstStartedAt->copy()->startOfDay();

        if (TrainerUser::query()->where('trainer_id', $trainer->id)->where('center_user_id', $centerUser->id)->exists()) {
            throw new RuntimeException("다 쓴 이용권을 만들 회원 {$userName} 은 이미 {$trainerName} 트레이너와 이어져 있습니다.");
        }

        $ticket = PtTicket::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'name' => "PT {$lessonCount}회",
            'type' => PtProductType::NORMAL,
            'lesson_count' => $lessonCount,
            'lesson_minutes' => 60,
            'price' => $lessonCount * 90000,
            'started_on' => $firstStartedAt->toDateString(),
            'expired_on' => $lastStartedAt->toDateString(),
            'created_at' => $boughtAt,
            'updated_at' => $boughtAt,
        ]);

        TrainerUser::factory()->create([
            'trainer_id' => $trainer->id,
            'center_user_id' => $centerUser->id,
            'source' => TrainerUserSource::TICKET,
            'created_at' => $boughtAt,
            'updated_at' => $boughtAt,
        ]);

        return $ticket;
    }

    /*
     * 이미 있는 김민수 완료 수업에 다는 화면 문구 리뷰. Figma 날짜는 07 과 같이 5월 12일을 오늘로 보고 지금 기준으로 옮겼다 (5월 9일은 3일 전, 4월 27일은 15일 전).
     *   이지훈 3일 전 "11회차 진행 중": 내 프로필 최근 리뷰. 3일 전 리뷰가 셋이라 이도윤 다음이다
     *   이지훈 5월 9일(3일 전) 답글 있음: 리뷰 관리 첫 카드 예시. 12 메시지의 후기 등록 후 대화와 같은 행이다
     *   박민지 1주 전, 박지영 4월 27일 나만 보기
     * 이지훈은 여름맞이 특가 PT 30회권, 박지영은 PT 10회, 박민지는 이번달 정산 PT 30회의 지난 완료 수업에 단다 (findScreenReviewLesson).
     * 박민지가 달 초라 김민수와 끝낸 수업이 없으면 박민지 리뷰는 두지 않는다. 답글이 있는 화면 문구 리뷰 수를 돌려준다
     */
    private function createKimMinsuScreenReviewsOnExistingLessons(): int
    {
        $repliedCount = 0;

        [$lesson, $createdAt] = $this->findScreenReviewLesson('이지훈', now()->subDays(3)->subHour());
        $this->createScreenReview($lesson, $createdAt, self::LEE_JIHOON_RECENT_REVIEW, LessonSatisfaction::LIKE, self::LEE_JIHOON_RECENT_REVIEW_KEYWORDS);

        [$lesson, $createdAt] = $this->findScreenReviewLesson('이지훈', now()->subDays(3)->subHours(2));
        $this->createScreenReview($lesson, $createdAt, self::LEE_JIHOON_REPLIED_REVIEW, LessonSatisfaction::LIKE, self::LEE_JIHOON_REPLIED_REVIEW_KEYWORDS, [
            'reply' => self::LEE_JIHOON_REVIEW_REPLY,
            'replied_at' => $createdAt->copy()->addMinutes(30)->format('Y-m-d H:i:s'),
        ]);
        $repliedCount++;

        $parkMinji = $this->findScreenReviewLesson('박민지', now()->subWeek());
        if ($parkMinji !== null) {
            [$lesson, $createdAt] = $parkMinji;
            $this->createScreenReview($lesson, $createdAt, self::PARK_MINJI_REVIEW, LessonSatisfaction::LIKE, self::PARK_MINJI_REVIEW_KEYWORDS, [
                'reply' => '꾸준히 나와 주셔서 감사해요. 다음 수업도 함께해요!',
                'replied_at' => $createdAt->copy()->addHours(2)->format('Y-m-d H:i:s'),
            ]);
            $repliedCount++;
        }

        [$lesson, $createdAt] = $this->findScreenReviewLesson('박지영', now()->subDays(15));
        $this->createScreenReview($lesson, $createdAt, self::PARK_JIYOUNG_PRIVATE_REVIEW, null, [], ['is_private' => 1]);

        return $repliedCount;
    }

    /*
     * 그 회원의 김민수 완료 수업 가운데 리뷰가 없는 것에 $wantedAt 에 쓴 리뷰를 둘 [수업, 쓴 시각]. 그 전에 끝난 수업이 없으면 그 뒤 처음 끝난 수업이 끝난 1분 뒤에 쓴다.
     * 3일 전 화면 문구 리뷰 셋이 최근 리뷰 맨 앞에 오게 그 뒤 3시간 안에 끝난 수업은 쓰지 않는다. 쓸 수 있는 수업이 없으면 null
     */
    private function findScreenReviewLesson(string $userName, Carbon $wantedAt): ?array
    {
        $latestEndedAt = now()->subDays(3)->subHours(3)->format('Y-m-d H:i:s');
        $lessons = Lesson::query()
            ->where('trainer_id', $this->trainers['김민수']->id)
            ->where('center_user_id', $this->centerUsers[$userName]->id)
            ->where('status', LessonStatus::COMPLETED)
            ->where('ended_at', '<=', max($latestEndedAt, $wantedAt->format('Y-m-d H:i:s')))
            ->whereDoesntHave('review')
            ->orderBy('ended_at')
            ->orderBy('id')
            ->get();

        $lessonBefore = $lessons->filter(fn (Lesson $lesson) => $lesson->ended_at <= $wantedAt->format('Y-m-d H:i:s'))->last();
        if ($lessonBefore) {
            return [$lessonBefore, $wantedAt];
        }

        $lessonAfter = $lessons->first();

        return $lessonAfter ? [$lessonAfter, Carbon::parse($lessonAfter->ended_at)->addMinute()] : null;
    }

    private function createScreenReview(Lesson $lesson, Carbon $createdAt, string $content, ?string $satisfaction, array $keywords, array $attributes = []): Review
    {
        $this->rememberSatisfaction($lesson, $satisfaction, $createdAt->format('Y-m-d H:i:s'), $keywords);

        return Review::factory()->create([
            'lesson_id' => $lesson->id,
            'center_id' => $lesson->center_id,
            'center_user_id' => $lesson->center_user_id,
            'trainer_id' => $lesson->trainer_id,
            'content' => $content,
            'reply' => null,
            'replied_at' => null,
            'is_private' => 0,
            ...$attributes,
            'created_at' => $createdAt,
            'updated_at' => $attributes['replied_at'] ?? $createdAt,
        ]);
    }

    private static function getKimMinsuReviewAttributes(int $index, int $screenRepliedCount): array
    {
        return [
            'satisfaction' => $index >= 118 ? null : self::getPatternSatisfaction($index),
            'is_replied' => $index < self::KIM_MINSU_REVIEW_SUMMARY['replied_count'] - $screenRepliedCount,
            'is_private' => (int) ($index === 110),
        ];
    }

    private static function getReviewAttributes(string $trainerName, int $index): array
    {
        return [
            'satisfaction' => $trainerName === '도현' ? LessonSatisfaction::LIKE : self::getPatternSatisfaction($index),
            'is_replied' => $index % 4 !== 3,
            'is_private' => 0,
        ];
    }

    private static function getPatternSatisfaction(int $index): ?string
    {
        return $index % 10 === 9 ? null : LessonSatisfaction::LIKE;
    }

    // 완료 수업 뒤 몇 시간 안에 쓴 리뷰 한 행 (한 번에 넣는다). 답글은 다음 날 단다
    private function makeReviewRow(Lesson $lesson, int $index, array $attributes): array
    {
        $createdAt = Carbon::parse($lesson->ended_at)->addHours(1 + $index % 6);
        $factory = $attributes['is_replied'] ? Review::factory()->replied() : Review::factory();
        $review = $factory->make([
            'lesson_id' => $lesson->id,
            'center_id' => $lesson->center_id,
            'center_user_id' => $lesson->center_user_id,
            'trainer_id' => $lesson->trainer_id,
            'is_private' => $attributes['is_private'],
        ]);

        if ($attributes['is_replied']) {
            $review->replied_at = $createdAt->copy()->addDay()->format('Y-m-d H:i:s');
        }

        return [
            ...$review->getAttributes(),
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $review->replied_at ?? $createdAt->format('Y-m-d H:i:s'),
        ];
    }

    public function createSatisfactions()
    {
        $keywordRows = [];

        foreach ($this->reviewSatisfactions as $lessonId => [$satisfaction, $respondedAt, $keywords]) {
            Lesson::query()->whereKey($lessonId)->update([
                'satisfaction' => $satisfaction,
                'satisfaction_responded_at' => $respondedAt,
            ]);

            foreach ($keywords as $keyword) {
                $keywordRows[] = ['lesson_id' => $lessonId, 'keyword' => $keyword, 'created_at' => $respondedAt, 'updated_at' => $respondedAt];
            }
        }

        collect($keywordRows)->chunk(self::INSERT_CHUNK_SIZE)->each(fn (Collection $chunk) => LessonKeyword::query()->insert($chunk->values()->all()));

        $kimMinsu = $this->trainers['김민수'];
        $checkedAt = Lesson::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('satisfaction', LessonSatisfaction::LIKE)
            ->orderByDesc('satisfaction_responded_at')
            ->skip(self::SATISFACTION_NEW_COUNT)
            ->value('satisfaction_responded_at');
        $kimMinsu->trainerProfile->update(['satisfaction_checked_at' => $checkedAt]);

        return $this;
    }

    /*
     * 메시지 (12). 회원 이지훈 대화 목록(김민수 트레이너, 최서연 트레이너)과 트레이너 김민수 대화 목록 첫 두 행(이지훈, 정태호)이 화면 행 그대로다.
     *   김민수와 이수민: 그제 받은 읽지 않은 메시지 2개. 03 트레이너 홈 문의 카드 "1 응답" 이 0 이 되지 않게 더한 셋째 행이다.
     *     김민수의 짐무드 선릉점 이지훈 대화에도 읽지 않은 메시지가 있지만 지금 센터가 아니라 목록과 문의 카드에 들지 않는다
     *   이지훈과 김민수: 오늘 트레이너 대화 상세 5건 (LEE_JIHOON_TODAY_MESSAGES). 그 전에 리뷰 관리 이지훈 예시 리뷰를 받은 수업의 PT 수업 종료 카드(만족도 좋아요로 응답),
     *     어제 수업일지 도착 카드(알림 시더가 고른 일지)와 어제 김민수가 보낸 사진, 파일 (파일은 public 의 예시 이미지)
     *   이지훈과 최서연, 김민수와 정태호: 어제. 김민수와 박지영: 메시지 없이 열기만 한 대화 (목록에서 빠진다)
     *   대표 박지훈과 박서연: 회원 메시지 패널 5건. 설계서는 박서연이 앱 미연동이라 이지훈에게 두었지만 00 시더가 박서연을 메시지 예시로 앱과 이었고,
     *     지금 PT 이용권 트레이너도 김민수라 Figma 대로 박서연에게 둔다 (이지훈 대화 목록이 화면 두 행 그대로다)
     *   대표와 트레이너 대화는 만들지 않는다 (트레이너와 대화 패널의 빈 상태)
     * Figma 는 트레이너 목록 이지훈 행에도 읽지 않은 수 2 를 그렸지만 같은 대화라 두 쪽을 함께 맞출 수 없어 회원 목록 값을 따른다.
     * 차단: 박지영이 김민수, 장인범을 차단했다 (채팅 설정 "트레이너 2명"). 이지훈의 김민수 대화는 차단 전 모습이라 같은 김민수 회원 박지영에게 둔다
     */
    public function createConversations()
    {
        $gangnam = $this->centers['강남점'];
        $owner = Owner::query()->findOrFail($gangnam->owner_id);
        $kimMinsu = $this->trainers['김민수'];
        $leeJihoon = User::query()->findOrFail($this->centerUsers['이지훈']->user_id);
        $senders = [User::class => $leeJihoon, Trainer::class => $kimMinsu];

        // [대화, 보낸 사람, 종류, 글, 수업 id, 보낸 시각, 읽은 시각, 첨부 이미지 경로]. 보낸 시각 순으로 넣어 메시지 id 가 최근일수록 크다
        $rows = [];

        // 알림 시더가 수업일지 도착 알림으로 가리키려고 먼저 연 대화다
        $kimMinsuConversation = $this->kimMinsuConversation;

        // 리뷰 관리 이지훈 예시 리뷰를 받은 수업이 끝날 때 들어온 PT 수업 종료 카드. 회원은 카드에서 만족도에 응답하며 읽었다 (만족도 시더가 좋아요로 채웠다)
        $repliedReview = Review::query()->with('lesson')->where('center_user_id', $this->centerUsers['이지훈']->id)->where('content', self::LEE_JIHOON_REPLIED_REVIEW)->firstOrFail();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::LESSON_ENDED, null, $repliedReview->lesson_id, Carbon::parse($repliedReview->lesson->ended_at), $repliedReview->created_at, null];

        // 수업일지 도착 카드. 알림 시더의 수업일지 도착 알림과 같은 일지, 같은 시각이고 회원은 알림을 눌러 읽었다
        $journalReadAt = $this->leeJihoonJournalArrivedAt->copy()->addHour();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::JOURNAL_ARRIVED, null, $this->leeJihoonArrivedJournal->lesson_id, $this->leeJihoonJournalArrivedAt, $journalReadAt, null];

        $yesterday = today()->subDay();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::PHOTO, null, null, $yesterday->copy()->setTime(20, 0), $yesterday->copy()->setTime(20, 30), 'images/user-trainer-profile/trainer_photo.png'];
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::FILE, null, null, $yesterday->copy()->setTime(20, 1), $yesterday->copy()->setTime(20, 30), 'images/user-trainers/trainer_photo_1.png'];

        foreach (self::LEE_JIHOON_TODAY_MESSAGES as [$senderClass, $sentTime, $type, $body, $readTime]) {
            $sentAt = self::getTodayMessageAt($sentTime, '14:14');
            // PT 수업 종료 카드는 이지훈의 김민수 완료 수업 가운데 만족도를 응답하지 않았고 카드보다 먼저 끝난 가장 최근 수업이다 ([만족도 응답]을 눌러 응답할 수 있다)
            $lessonId = $type === MessageType::LESSON_ENDED ? Lesson::query()
                ->where('center_user_id', $this->centerUsers['이지훈']->id)
                ->where('trainer_id', $kimMinsu->id)
                ->where('status', LessonStatus::COMPLETED)
                ->where('ended_at', '<=', $sentAt->format('Y-m-d H:i:s'))
                ->whereNull('satisfaction')
                ->latest('ended_at')
                ->firstOrFail()
                ->id : null;

            $rows[] = [$kimMinsuConversation, $senders[$senderClass], $type, $body, $lessonId, $sentAt, $readTime ? self::getTodayMessageAt($readTime, '14:14') : null, null];
        }

        $choiSeoyeonConversation = $this->createConversation($gangnam, ConversationType::USER_TRAINER, $this->centerUsers['이지훈'], $this->trainers['최서연']);
        $rows[] = [$choiSeoyeonConversation, $leeJihoon, MessageType::TEXT, '이번 주 토요일 오전에 PT 상담 받을 수 있을까요?', null, $yesterday->copy()->setTime(20, 10), $yesterday->copy()->setTime(20, 20), null];
        $rows[] = [$choiSeoyeonConversation, $this->trainers['최서연'], MessageType::TEXT, self::CHOI_SEOYEON_REPLY, null, $yesterday->copy()->setTime(20, 25), null, null];

        $jungTaehoConversation = $this->createConversation($gangnam, ConversationType::USER_TRAINER, $this->centerUsers['정태호'], $kimMinsu);
        $rows[] = [$jungTaehoConversation, User::query()->findOrFail($this->centerUsers['정태호']->user_id), MessageType::TEXT, self::JUNG_TAEHO_MESSAGE, null, $yesterday->copy()->setTime(21, 30), $yesterday->copy()->setTime(21, 40), null];

        $this->createConversation($gangnam, ConversationType::USER_TRAINER, $this->centerUsers['박지영'], $kimMinsu)->update(['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);

        // 트레이너 홈 문의 카드 "1 응답" (03): 이수민이 그제 보낸 읽지 않은 메시지 2개. 김민수 대화 목록 셋째 행이다 (Figma 목록 두 행 뒤)
        $leeSuminConversation = $this->createConversation($gangnam, ConversationType::USER_TRAINER, $this->centerUsers['이수민'], $kimMinsu);
        $leeSumin = User::query()->findOrFail($this->centerUsers['이수민']->user_id);
        foreach (self::LEE_SUMIN_UNREAD_MESSAGES as [$sentTime, $body]) {
            $rows[] = [$leeSuminConversation, $leeSumin, MessageType::TEXT, $body, null, today()->subDays(2)->setTimeFromTimeString($sentTime), null, null];
        }

        // 홈 문의 카드가 세지 않는 것 확인용 (03): 김민수의 짐무드 선릉점 대화에 이지훈이 보낸 읽지 않은 메시지 (지금 센터가 아닌 센터 대화)
        $seolleungLeeJihoon = CenterUser::query()->where('center_id', $this->centers['짐무드 선릉점']->id)->where('user_id', $leeJihoon->id)->sole();
        $seolleungConversation = $this->createConversation($this->centers['짐무드 선릉점'], ConversationType::USER_TRAINER, $seolleungLeeJihoon, $kimMinsu);
        $rows[] = [$seolleungConversation, $leeJihoon, MessageType::TEXT, '선릉점에서도 다음 주에 수업 받을 수 있을까요?', null, today()->subDays(2)->setTime(21, 0), null, null];

        $ownerConversation = $this->createConversation($gangnam, ConversationType::OWNER_USER, $this->centerUsers['박서연'], null);
        $ownerSenders = [User::class => User::query()->findOrFail($this->centerUsers['박서연']->user_id), Owner::class => $owner];
        foreach (self::PARK_SEOYEON_OWNER_MESSAGES as [$senderClass, $sentTime, $body, $readTime]) {
            $rows[] = [$ownerConversation, $ownerSenders[$senderClass], MessageType::TEXT, $body, null, self::getTodayMessageAt($sentTime, '14:33'), $readTime ? self::getTodayMessageAt($readTime, '14:33') : null, null];
        }

        collect($rows)->sortBy(fn (array $row) => $row[5]->format('Y-m-d H:i:s'))->each(function (array $row) {
            [$conversation, $sender, $type, $body, $lessonId, $sentAt, $readAt, $imgPath] = $row;

            $message = Message::query()->create([
                'conversation_id' => $conversation->id,
                'sender_type' => $sender->getMorphClass(),
                'sender_id' => $sender->id,
                'type' => $type,
                'body' => $body,
                'lesson_id' => $lessonId,
                'read_at' => $readAt?->format('Y-m-d H:i:s'),
                'created_at' => $sentAt,
                'updated_at' => $readAt ?? $sentAt,
            ]);

            if ($imgPath !== null) {
                $this->attachImage($message, $type === MessageType::PHOTO ? 'photo_img' : 'attachment_file', $imgPath);
            }
        });

        // 대화를 연 시각은 첫 메시지 시각이다
        foreach ([$kimMinsuConversation, $choiSeoyeonConversation, $jungTaehoConversation, $leeSuminConversation, $seolleungConversation, $ownerConversation] as $conversation) {
            $openedAt = $conversation->messages()->min('created_at');
            $conversation->update(['created_at' => $openedAt, 'updated_at' => $openedAt]);
        }

        Block::factory()->create(['user_id' => $this->centerUsers['박지영']->user_id, 'trainer_id' => $kimMinsu->id, 'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)]);
        Block::factory()->create(['user_id' => $this->centerUsers['박지영']->user_id, 'trainer_id' => $this->trainers['장인범']->id, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);

        return $this;
    }

    /*
     * 오늘 그 시각에 보낸 메시지의 시각 (12 시더). 시더를 그 대화 마지막 메시지 시각($lastTime) 전에 돌리면
     * 마지막 메시지가 1분 전이 되게 대화 전체를 같은 만큼 앞당긴다 (보낸 순서와 간격은 그대로이고 보낸 메시지가 돌린 시각보다 앞이다)
     */
    public static function getTodayMessageAt(string $time, string $lastTime): Carbon
    {
        $lastAt = today()->setTimeFromTimeString($lastTime);
        $shiftedSeconds = max(0, now()->subMinute()->startOfMinute()->diffInSeconds($lastAt, false));

        return today()->setTimeFromTimeString($time)->subSeconds($shiftedSeconds);
    }

    private function createConversation(Center $center, string $type, ?CenterUser $centerUser, ?Trainer $trainer): Conversation
    {
        return Conversation::factory()->create([
            'center_id' => $center->id,
            'type' => $type,
            'center_user_id' => $centerUser?->id,
            'trainer_id' => $trainer?->id,
        ]);
    }

    /*
     * 결제 내역 표 최근 7일 47건 (화면 "1 - 8 / 47 건")과 지난달 같은 날짜 기간의 결제 (MoM 증감률 확인용).
     * 김민수가 아닌 트레이너의 1회 PT 결제이고 수업을 마치고 결제해 남은 횟수가 없다 (회원 상태와 지금 이용권이 바뀌지 않게, 이미 이어진 트레이너만 고른다).
     * 표 첫 페이지가 화면 8행 그대로 보이게 나흘 ~ 엿새 전에 두고, 첫 두 건은 현금, 계좌이체다.
     * 이틀 전에 가입한 문지호는 넣지 않는다 (수업이 가입일보다 앞에 생긴다, 11)
     */
    public function createRecentPayments()
    {
        $pairs = [['유다인', '박정호'], ['임수아', '박정호'], ['조현우', '최유리'], ['정태우', '이서연'], ['김재현', '이서연']];
        $prices = [60000, 70000, 80000, 90000, 100000, 120000];

        $recentCount = Payment::query()
            ->where('center_id', $this->centers['강남점']->id)
            ->paidWithin(today()->subDays(6)->toDateString(), today()->toDateString())
            ->count();

        for ($index = 0; $index < self::RECENT_PAYMENT_COUNT - $recentCount; $index++) {
            [$userName, $trainerName] = $pairs[$index % count($pairs)];
            $paidAt = today()->subDays(4 + $index % 3)->setTime(9 + intdiv($index, 3) % 12, 0);

            $this->createUsedSinglePtPayment($userName, $trainerName, $prices[$index % count($prices)], $paidAt, [PaymentMethod::CASH, PaymentMethod::TRANSFER][$index] ?? PaymentMethod::CARD);
        }

        /*
         * 지난달 같은 날짜 기간 (이번달 1일 ~ 오늘을 한 달 앞으로 옮긴 기간). 위 기간 버튼 처음 값의 증감률이 화면 "+18.2% MoM" 이 되게 그 기간 매출을 맞춘다.
         * 한 건이 2,000,000 원을 넘지 않게 나눠 기간 끝 쪽 사흘에 둔다 (천 원 단위, 나머지는 마지막 건)
         */
        $gangnamPayments = fn () => Payment::query()->where('center_id', $this->centers['강남점']->id);
        $salesAmount = (int) $gangnamPayments()->paidWithin(today()->startOfMonth()->toDateString(), today()->toDateString())->sum('amount');
        $previousStartedAt = today()->startOfMonth()->subMonthNoOverflow();
        $previousEndedAt = today()->endOfDay()->subMonthNoOverflow();
        $previousAmount = (int) $gangnamPayments()->paidWithin($previousStartedAt->toDateString(), $previousEndedAt->toDateString())->sum('amount');
        $missingAmount = (int) round($salesAmount / (1 + self::SALES_CHANGE_RATE / 100)) - $previousAmount;

        if ($missingAmount > 0) {
            $paymentCount = (int) ceil($missingAmount / 2000000);
            $baseAmount = intdiv($missingAmount, $paymentCount * 1000) * 1000;

            for ($index = 0; $index < $paymentCount; $index++) {
                [$userName, $trainerName] = $pairs[$index % count($pairs)];
                $price = $index === $paymentCount - 1 ? $missingAmount - $baseAmount * ($paymentCount - 1) : $baseAmount;
                $paidAt = $previousEndedAt->copy()->subDays($index % 3)->max($previousStartedAt)->copy()->setTime(9 + intdiv($index, 3), 0);

                $this->createUsedSinglePtPayment($userName, $trainerName, $price, $paidAt, PaymentMethod::CARD);
            }
        }

        return $this;
    }

    /*
     * 체크인 화면과 대표 웹 회원 관리 방문 수. Figma 의 오늘(달력 붉은 원 5월 14일)을 시더를 돌리는 날로 보고 며칠 전으로 옮겼다.
     * 이지훈은 최근 출석 행(3, 5, 7일 전)과 달력 테두리 원(1 ~ 6일 전)이 서로 맞지 않아 둘을 합쳐 1 ~ 7일 전 매일 넣는다.
     * 송예진(앱과 이어지지 않아 방문 0회, 정해야할것 04-D), 박서연, 아무 데이터 없는 회원은 출석이 없다
     */
    public function createCheckIns()
    {
        $recentRows = [3 => ['19:42', '21:08'], 5 => ['10:10', '11:30'], 7 => ['20:00', '21:15']];

        foreach (range(1, 7) as $daysAgo) {
            // 달력 테두리 원만 있는 날은 화면에 시각이 없어 최근 출석 첫 행 시각을 쓴다
            [$checkedInTime, $checkedOutTime] = $recentRows[$daysAgo] ?? ['19:42', '21:08'];
            $day = today()->subDays($daysAgo);

            $this->createCheckIn('이지훈', $day->copy()->setTimeFromTimeString($checkedInTime), $day->copy()->setTimeFromTimeString($checkedOutTime));
        }

        // 16 마이 값을 맞추려고 더한 날은 그날 19:00 수업(지금 이용권, 지난 이용권)보다 먼저 입장해 수업이 끝난 뒤 퇴장한다
        foreach (array_diff(self::getLeeJihoonCheckInDaysAgo(), range(1, 7)) as $daysAgo) {
            $day = today()->subDays($daysAgo);

            $this->createCheckIn('이지훈', $day->copy()->setTime(18, 40), $day->copy()->setTime(20, 20));
        }

        // 오늘 입장하고 퇴장하지 않은 모습 (머문 시간 null)
        $this->createCheckIn('박지영', $this->todayAtOrNow(7, 50), null);

        // 대표 웹 회원 관리 방문 수 20회, 마지막 어제 19:00
        foreach (range(1, 20) as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(19, 0);
            $this->createCheckIn('정태우', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        // 대표 웹 회원 관리 방문 수 40회, 마지막 오늘 13:00 (아직 퇴장하지 않았다)
        $this->createCheckIn('유다인', $this->todayAtOrNow(13, 0), null);
        foreach (range(1, 39) as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(13, 0);
            $this->createCheckIn('유다인', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        // 휴면: 이용권이 남았지만 마지막 출석이 15일 전이다 (대표 회원 표 조현우 휴면)
        foreach ([15, 18, 21] as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(19, 0);
            $this->createCheckIn('조현우', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        return $this;
    }

    /*
     * 이지훈이 출석한 날 (며칠 전). 04 체크인 화면의 1 ~ 7일 전에 16 마이 "12일 연속", "총 출석 68" 이 되게 8 ~ 12일 전을 더해 어제까지 12일 이어지고,
     * 13일 전은 비우고 14일 전부터 이틀마다 모두 68회가 되게 넣는다. 오늘은 출석하지 않아 어제부터 세는 규칙을 확인한다.
     * 한 달 전 같은 날(03 대시보드 일일 앱 출석의 비교 날)은 뺀다. 가장 앞 날(126일 전 안)도 가입일(260일 전)과 12개월 회원권 시작일(250일 전 즈음)보다 뒤다
     */
    public static function getLeeJihoonCheckInDaysAgo(): array
    {
        $comparisonDaysAgo = (int) today()->subMonthNoOverflow()->diffInDays(today());
        $earlierDaysAgo = collect(range(self::LEE_JIHOON_CONSECUTIVE_CHECK_IN_DAYS + 2, 200, 2))
            ->reject(fn (int $daysAgo) => $daysAgo === $comparisonDaysAgo)
            ->take(self::LEE_JIHOON_CHECK_IN_COUNT - self::LEE_JIHOON_CONSECUTIVE_CHECK_IN_DAYS)
            ->values()
            ->all();

        return [...range(1, self::LEE_JIHOON_CONSECUTIVE_CHECK_IN_DAYS), ...$earlierDaysAgo];
    }

    /*
     * 공지, 이벤트 (13). Figma 2026.05.20 을 오늘로 보고 게시일의 순서와 간격을 지킨다 (5월 1일은 19일 전). 작성자는 대표 박지훈이다.
     *   강남점 대표 목록 행(공지 이벤트01): 최신순(작성 시각 역순)으로 첫 7행이 화면 행 그대로다. 그래서 다른 강남점 글은 임시저장 행(22일 전 10:00)보다 앞서 썼다
     *     (5월, 4월 휴무 안내는 미리 써 두고 예약으로 발행했다)
     *   회원앱 소식, 트레이너앱 헬스장 소식 예시: 두 앱에 다 보이게 노출 대상이 전체 회원, 트레이너다
     *   4월, 3월 휴무 안내: 15 알림 시더의 공지 알림(20일 전 16:23, 31일 전)이 가리키는 글이다. 13 설계에 없어 알림 제목으로 그 시각에 게시한 글을 더했다
     *   역삼점 5월 휴무 안내: 센터 구분 확인용
     * 푸시를 켠 게시중 글은 보낸 시각(pushed_at)이 있어 예약 작업(notices:push)이 다시 보내지 않는다. 푸시를 켠 예약 글(친구 추천 이벤트)은 발행 시각에 보낸다
     */
    public function createNotices()
    {
        $gangnam = $this->centers['강남점'];
        $today = today();
        // 회원앱 소식과 트레이너앱 헬스장 소식에 다 보이는 노출 대상
        $bothAppAudiences = [NoticeAudience::ALL, NoticeAudience::TRAINER];

        // 대표 목록 행 (화면 순서)
        $inspection = $this->createNotice($gangnam, [
            'title' => '5월 시설 정기점검 안내 (러닝머신 교체)',
            'description' => '<p>러닝머신을 새 기기로 바꾸는 시설 정기점검을 합니다. 점검하는 동안 유산소 구역 이용이 제한되니 이용에 참고 부탁드립니다.</p>',
            'published_at' => $this->todayAtOrNow(9, 0),
            'is_banner' => 1,
            'audiences' => [NoticeAudience::ALL],
        ]);
        $summerPt = $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '여름맞이 PT 10회 등록 시 2회 추가 증정 🎁',
            'description' => '<p>이벤트 기간에 PT 10회를 등록하시면 2회를 더 드립니다.</p>',
            'published_at' => $today->copy()->subDays(2)->setTime(10, 0),
            'started_on' => $today->copy()->subDays(2),
            'ended_on' => $today->copy()->addDays(41),
            'audiences' => [NoticeAudience::PT],
        ]);
        $shower = $this->createNotice($gangnam, [
            'title' => '샤워실 온수 공급 시간 변경 안내',
            'description' => '<p>샤워실 온수 공급 시간이 06:00 ~ 23:00으로 바뀝니다.</p>',
            'published_at' => $today->copy()->subDays(6)->setTime(10, 0),
            'audiences' => [NoticeAudience::PT],
        ]);
        $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '친구 추천 이벤트: 추천인, 신규회원 모두 1개월 무료',
            'description' => '<p>친구를 추천하시면 추천인과 신규 회원 모두 1개월 이용권을 드립니다.</p>',
            'published_at' => $today->copy()->addDays(12)->setTime(9, 0),
            'started_on' => $today->copy()->addDays(12),
            'ended_on' => $today->copy()->addDays(41),
            'is_push' => 1,
            'audiences' => [NoticeAudience::ALL],
        ], $today->copy()->subDays(10)->setTime(10, 0));
        $parking = $this->createNotice($gangnam, [
            'title' => '주차장 만차 시 인근 공영주차장 이용 안내',
            'description' => '<p>주차장이 만차일 때는 인근 공영주차장을 이용해 주세요. 주차 확인은 프런트에서 도와드립니다.</p>',
            'published_at' => $today->copy()->subDays(14)->setTime(10, 0),
            'audiences' => [NoticeAudience::TRAINER],
        ]);
        // 기간이 화면에 없어 끝 날짜를 어제로 둔다 (시작 날짜가 없어 대표 목록에 기간 줄이 없다)
        $attendance = $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '4월 출석왕 이벤트 결과 발표',
            'description' => '<p>4월 출석왕 이벤트 결과를 발표합니다. 당첨되신 회원님께는 따로 연락드립니다.</p>',
            'published_at' => $today->copy()->subDays(19)->setTime(10, 0),
            'ended_on' => $today->copy()->subDay(),
            'audiences' => [NoticeAudience::ALL],
        ]);
        $this->createNotice($gangnam, [
            'title' => '개인정보 처리방침 개정 안내',
            'description' => '<p>개인정보 처리방침 개정 내용을 안내드립니다.</p>',
            'audiences' => [NoticeAudience::ALL],
        ], $today->copy()->subDays(22)->setTime(10, 0));

        // 회원앱 소식, 트레이너앱 헬스장 소식 예시 (게시글화면 5월 휴무 안내는 화면에 사진이 없어 public 의 그림 하나를 붙인다)
        $mayHolidayPublishedAt = $today->copy()->subDays(19)->setTime(9, 0);
        $this->notices['5월 휴무 안내 (어린이날)'] = $this->createNotice($gangnam, [
            'title' => '5월 휴무 안내 (어린이날)',
            'description' => self::MAY_HOLIDAY_DESCRIPTION,
            'published_at' => $mayHolidayPublishedAt,
            'is_push' => 1,
            'pushed_at' => $mayHolidayPublishedAt,
            'audiences' => $bothAppAudiences,
        ], $today->copy()->subDays(23)->setTime(10, 0));
        $this->attachImage($this->notices['5월 휴무 안내 (어린이날)'], 'imgs', 'images/banner1.png');

        collect(range(1, 12))->each(fn () => $this->createNotice($gangnam, [
            'title' => '락커룸 정기 청소 일정',
            'description' => '<p>락커룸 정기 청소를 합니다. 청소하는 동안 락커룸 이용이 잠시 제한됩니다.</p>',
            'published_at' => $today->copy()->subDays(22)->setTime(9, 0),
            'audiences' => $bothAppAudiences,
        ]));

        $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '여름맞이 특별 할인!',
            'description' => '<p>여름맞이 특별 할인 이벤트를 진행합니다.</p>',
            'published_at' => $today->copy()->subDays(26)->setTime(9, 0),
            'audiences' => $bothAppAudiences,
        ]);

        collect(range(1, 9))->each(fn () => $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '친구 추천 시 10,000P 적립',
            'description' => '<p>친구를 추천하시면 10,000P를 적립해 드립니다.</p>',
            'published_at' => $today->copy()->subDays(30)->setTime(9, 0),
            'audiences' => $bothAppAudiences,
        ]));

        // 이벤트 배너 "~ 5월 31일까지" (11일 뒤). 게시 시각은 화면에 없어 지난 시각으로 둔다
        $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '5월 가정의 달, PT 패키지 최대 20% 할인!',
            'description' => '<p>5월 가정의 달을 맞아 PT 패키지를 최대 20% 할인합니다.</p>',
            'published_at' => $today->copy()->subDays(24)->setTime(9, 0),
            'ended_on' => $today->copy()->addDays(11),
            'is_banner' => 1,
            'audiences' => $bothAppAudiences,
        ]);

        // 15 알림 시더의 4월, 3월 휴무 안내 알림이 가리키는 글. 알림 시각에 게시하고 알렸다
        $aprilHolidayPublishedAt = $today->copy()->subDays(20)->setTime(16, 23);
        $this->notices['4월 휴무 안내'] = $this->createNotice($gangnam, [
            'title' => '4월 휴무 안내',
            'description' => '<p>4월 휴무 일정을 안내드립니다.</p>',
            'published_at' => $aprilHolidayPublishedAt,
            'is_push' => 1,
            'pushed_at' => $aprilHolidayPublishedAt,
            'audiences' => $bothAppAudiences,
        ], $today->copy()->subDays(23)->setTime(11, 0));

        $marchHolidayPublishedAt = now()->subDays(31);
        $this->notices['3월 휴무 안내'] = $this->createNotice($gangnam, [
            'title' => '3월 휴무 안내',
            'description' => '<p>3월 휴무 일정을 안내드립니다.</p>',
            'published_at' => $marchHolidayPublishedAt,
            'is_push' => 1,
            'pushed_at' => $marchHolidayPublishedAt,
            'audiences' => $bothAppAudiences,
        ]);

        $this->createNotice($this->centers['역삼점'], [
            'title' => '5월 휴무 안내 (어린이날)',
            'description' => self::MAY_HOLIDAY_DESCRIPTION,
            'published_at' => $mayHolidayPublishedAt,
            'audiences' => $bothAppAudiences,
        ], $today->copy()->subDays(23)->setTime(10, 0));

        /*
         * 대표 목록 행의 조회수. 게시한 날부터 오늘(종료된 글은 끝 날)까지 날마다 나눈다. 트레이너 대상 글(주차장 안내)은 트레이너가 봤다.
         * 다른 글이 모두 이번 달에 게시됐을 수 있어(이번 달 20일 이후에 돌리면) 3월 휴무 안내(31일 전)를 날마다 봐서 지난 달 조회를 둔다
         */
        $viewCounts = self::NOTICE_BOARD_VIEW_COUNTS;
        $this->createNoticeViews([
            [$inspection, User::class, $viewCounts[$inspection->title], $today, $today],
            [$summerPt, User::class, $viewCounts[$summerPt->title], $today->copy()->subDays(2), $today],
            [$shower, User::class, $viewCounts[$shower->title], $today->copy()->subDays(6), $today],
            [$parking, Trainer::class, $viewCounts[$parking->title], $today->copy()->subDays(14), $today],
            [$attendance, User::class, $viewCounts[$attendance->title], $today->copy()->subDays(19), $today->copy()->subDay()],
            [$this->notices['3월 휴무 안내'], User::class, 96, $marchHolidayPublishedAt, $today],
        ]);

        return $this;
    }

    /*
     * 두 앱 알림 카드 문구 그대로. Figma 날짜끼리 맞지 않아(오늘 5월 13일인데 지난 날이 5월 14일, 4월 16일은 30일 밖) 지금 기준 상대 시각으로 넣는다.
     * 이지훈 칩 개수가 화면대로 전체 4, PT 2, 공지사항 2, 이벤트 0 이 된다
     */
    public function createNotifications()
    {
        $leeJihoon = User::query()->findOrFail($this->centerUsers['이지훈']->user_id);
        $kimMinsu = $this->trainers['김민수'];

        // 오늘 19:00 이지훈 11회차 수업. 08 수업일지 시더가 진행 중으로 바꿨다 (수업 진행 중 화면과 알림 화면이 Figma 의 다른 시각이다)
        $todayLesson = Lesson::query()
            ->where('center_user_id', $this->centerUsers['이지훈']->id)
            ->where('trainer_id', $kimMinsu->id)
            ->scheduledOn(today()->toDateString())
            ->sole();

        $yesterdayAt = today()->subDay()->setTime(13, 58);

        // 미작성 알림이 가리키는 수업: 알림을 만든 때보다 24시간 넘게 앞서 끝났고 일지를 작성하지 않은 김민수 완료 수업
        $journalMissingLesson = Lesson::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('status', LessonStatus::COMPLETED)
            ->where('ended_at', '<=', $yesterdayAt->copy()->subDay())
            ->whereDoesntHave('journal', fn ($journalQuery) => $journalQuery->whereNotNull('written_at'))
            ->latest('ended_at')
            ->firstOrFail();

        /*
         * 도착 알림의 일지: 알림을 만든 때보다 앞서 작성한 이지훈의 가장 최근 일지. 알림은 그 일지 카드(수업일지 도착)가 있는 김민수 대화를 가리킨다 (Conversation::sendLessonNotice).
         * 대화와 카드는 메시지 시더(createConversations)가 같은 대화에 같은 시각으로 넣는다
         */
        $this->leeJihoonArrivedJournal = LessonJournal::query()
            ->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->where('center_user_id', $this->centerUsers['이지훈']->id))
            ->where('written_at', '<=', $yesterdayAt->format('Y-m-d H:i:s'))
            ->latest('written_at')
            ->firstOrFail();
        $this->leeJihoonJournalArrivedAt = $yesterdayAt->copy();
        $this->kimMinsuConversation = $this->createConversation($this->centers['강남점'], ConversationType::USER_TRAINER, $this->centerUsers['이지훈'], $kimMinsu);

        $reminderMessage = '오늘 ' . Carbon::parse($todayLesson->scheduled_started_at)->format('H:i') . ' PT 30분 전이에요.';

        /*
         * 공지 알림은 13 공지 시더의 강남점 글(createNotices)을 가리킨다. 4월, 3월 휴무 안내 알림 시각은 그 글을 게시하고 알린 시각이다.
         * 5월 휴무 안내는 Figma 알림 카드가 1시간 전, 게시글이 5월 1일(19일 전)이라 서로 맞지 않아 알림 카드 시각을 따른다
         */
        $mayHoliday = $this->notices['5월 휴무 안내 (어린이날)'];
        $aprilHoliday = $this->notices['4월 휴무 안내'];
        $marchHoliday = $this->notices['3월 휴무 안내'];

        $rows = [
            [$leeJihoon, NotificationType::LESSON_REMINDER, '김민수 트레이너', $reminderMessage, $todayLesson, now()->subMinutes(10), false],
            [$leeJihoon, NotificationType::NOTICE_PUBLISHED, '5월 휴무 안내 (어린이날)', '새 공지가 등록됐어요', $mayHoliday, now()->subHour(), false],
            [$leeJihoon, NotificationType::JOURNAL_WRITTEN, '수업일지가 도착했어요', '김민수 트레이너가 수업일지를 보냈어요.', $this->kimMinsuConversation, $yesterdayAt, true],
            [$leeJihoon, NotificationType::NOTICE_PUBLISHED, '4월 휴무 안내', '새 공지가 등록됐어요', $aprilHoliday, Carbon::parse($aprilHoliday->pushed_at), true],
            // 30일이 지나 목록에 나오지 않고 정리 스케줄이 지운다
            [$leeJihoon, NotificationType::NOTICE_PUBLISHED, '3월 휴무 안내', '새 공지가 등록됐어요', $marchHoliday, Carbon::parse($marchHoliday->pushed_at), true],
            [$kimMinsu, NotificationType::LESSON_REMINDER, '이지훈', $reminderMessage, $todayLesson, now()->subMinutes(10), false],
            [$kimMinsu, NotificationType::NOTICE_PUBLISHED, '5월 휴무 안내 (어린이날)', '새 공지가 등록됐어요', $mayHoliday, now()->subHour(), false],
            [$kimMinsu, NotificationType::JOURNAL_MISSING, '아직 작성하지 않은 수업 일지가 있어요!', '놓치지 말고 일지를 작성해주세요', $journalMissingLesson, $yesterdayAt, true],
            [$kimMinsu, NotificationType::NOTICE_PUBLISHED, '4월 휴무 안내', '새 공지가 등록됐어요', $aprilHoliday, Carbon::parse($aprilHoliday->pushed_at), true],
        ];

        foreach ($rows as [$account, $type, $title, $message, $notifiable, $createdAt, $isRead]) {
            Notification::factory()->for($account, 'account')->create([
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'notifiable_type' => $notifiable?->getMorphClass(),
                'notifiable_id' => $notifiable?->getKey(),
                'read_at' => $isRead ? $createdAt->copy()->addHour() : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        // 공지 알림이 오지 않는 회원, 목록에만 남는 회원
        NotificationSetting::factory()->for($this->centerUsers['박지영']->user, 'account')->create(['type' => NotificationSettingType::NEWS, 'is_enabled' => 0]);
        NotificationSetting::factory()->for($this->centerUsers['김민지']->user, 'account')->create(['type' => NotificationSettingType::PUSH, 'is_enabled' => 0]);

        return $this;
    }

    /*
     * 이지훈(강남점) 루틴. 회원 루틴확인 첫 카드 4장은 하체 집중 루틴이다 (김민수 3장, 박정호 1장. 최근에 쓴 것부터).
     * 난이도는 화면 예시가 없어 김민수의 저장한 하체 루틴 4개에 입문, 초급, 중급, 상급을 하나씩 넣었고, 화요일 하체 데이의 목표 시간도 예시가 없어 45분으로 뒀다.
     * 분기 확인용: 김민수 임시저장 1개(회원에게 안 보인다), 박정호가 쓴 루틴 1개(김민수에게 안 보인다), 운동이 없는 저장한 루틴 1개(루틴 시작 거부)
     */
    public function createRoutines()
    {
        $exercises = Exercise::query()->get()->keyBy('name');
        $routineExercisesOf = fn (array $exerciseNames) => collect($exerciseNames)
            ->map(fn (string $exerciseName) => [$exercises[$exerciseName], self::ROUTINE_SETS, $exerciseName === '바벨 백 스쿼트' ? self::SQUAT_SETTINGS : []])
            ->all();

        // 박정호도 이지훈의 담당이다 (회원이 트레이너 코드로 등록했다)
        TrainerUser::factory()->byCode()->create([
            'trainer_id' => $this->trainers['박정호']->id,
            'center_user_id' => $this->centerUsers['이지훈']->id,
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);

        // 덤벨 런지 1세트는 맨몸이다 (Figma 0kg일때 텍스트대치)
        $tuesdayExercises = $routineExercisesOf(self::TUESDAY_LOWER_EXERCISES);
        $tuesdayExercises[4][1][0] = [RoutineSetType::WARMUP, 0, 12];

        $this->routines['화요일 하체 데이'] = $this->createRoutine('김민수', ['title' => '화요일 하체 데이', 'difficulty' => RoutineDifficulty::BEGINNER], $tuesdayExercises, now()->subDays(14));

        foreach ([RoutineDifficulty::NOVICE => 10, RoutineDifficulty::INTERMEDIATE => 9, RoutineDifficulty::ADVANCED => 8] as $difficulty => $daysAgo) {
            $this->routines["하체 집중 루틴 {$difficulty}"] = $this->createRoutine('김민수', ['title' => '하체 집중 루틴', 'difficulty' => $difficulty], $routineExercisesOf(self::FOCUSED_LOWER_EXERCISES), now()->subDays($daysAgo));
        }

        $this->createRoutine('박정호', ['title' => '하체 집중 루틴', 'difficulty' => RoutineDifficulty::INTERMEDIATE], $routineExercisesOf(self::FOCUSED_LOWER_EXERCISES), now()->subDays(7));

        // 일지 작성 구성 운동 행 예시 (바벨 백 스쿼트 4세트 10회 60kg, 레그 컬 3세트 15회 40kg). 부위, 난이도, 목표 시간 없이 이름만 있다
        $this->createRoutine('김민수', ['title' => '하체 집중 루틴', 'body_part' => null, 'difficulty' => null, 'target_minutes' => null, 'is_draft' => 1], [
            [$exercises['바벨 백 스쿼트'], array_fill(0, 4, [RoutineSetType::MAIN, 60, 10]), []],
            [$exercises['레그 컬'], array_fill(0, 3, [RoutineSetType::MAIN, 40, 15]), []],
        ], now()->subDay());

        // 운동이 하나도 없는 저장한 루틴 (상체 운동은 운영 전에 관리자가 등록한다)
        $this->createRoutine('김민수', ['title' => '상체 집중 루틴', 'body_part' => BodyPart::UPPER, 'difficulty' => RoutineDifficulty::BEGINNER], [], now()->subDays(20));

        return $this;
    }

    /*
     * 이지훈 운동 기록. 실제 값은 목표값과 같고, 바벨 백 스쿼트 SET 2 만 목표(70kg 10회)와 다른 70kg 8회다.
     *   화요일 하체 데이: 오늘 시작해 끝나지 않았다 (루틴 진행 화면). 앞 운동 3개는 모든 세트, 바벨 백 스쿼트는 SET 1, 2 를 마쳐 지금 세트가 SET 3 (80kg 8회)이다.
     *     시작은 40분 전이고 그때가 어제면 오늘 0시다. 세트 완료 시각은 시작과 지금 사이에 고르게 둔다 (시더를 돌린 시각보다 앞)
     *   하체 집중 루틴(초급): 어제 시작해 모든 세트를 마쳤다
     *   하체 집중 루틴(중급): 어제 시작해 끝내지 않았다 (오늘 시작하면 이어지지 않고 새 운동이 생긴다)
     */
    public function createWorkouts()
    {
        $tuesdayStartedAt = now()->subMinutes(40)->max(today())->copy();
        $tuesdaySeconds = (int) $tuesdayStartedAt->diffInSeconds(now());
        $tuesdaySets = $this->routines['화요일 하체 데이']->getOrderedRoutineSets()->take(self::TUESDAY_COMPLETED_SET_COUNT);

        $this->createWorkout($this->routines['화요일 하체 데이'], $tuesdayStartedAt, null, $tuesdaySets->map(
            fn (RoutineSet $routineSet, int $index) => [$routineSet, $tuesdayStartedAt->copy()->addSeconds(intdiv($tuesdaySeconds * ($index + 1), self::TUESDAY_COMPLETED_SET_COUNT + 1))]
        ));

        $completedRoutine = $this->routines['하체 집중 루틴 ' . RoutineDifficulty::NOVICE];
        $completedStartedAt = today()->subDay()->setTime(19, 0);
        $completedSets = $completedRoutine->getOrderedRoutineSets()->map(
            fn (RoutineSet $routineSet, int $index) => [$routineSet, $completedStartedAt->copy()->addMinutes(($index + 1) * 2)]
        );
        $this->createWorkout($completedRoutine, $completedStartedAt, $completedSets->last()[1], $completedSets);

        $unfinishedRoutine = $this->routines['하체 집중 루틴 ' . RoutineDifficulty::INTERMEDIATE];
        $unfinishedStartedAt = today()->subDay()->setTime(7, 0);
        $unfinishedSets = $unfinishedRoutine->getOrderedRoutineSets()->take(2)->map(
            fn (RoutineSet $routineSet, int $index) => [$routineSet, $unfinishedStartedAt->copy()->addMinutes(($index + 1) * 2)]
        );
        $this->createWorkout($unfinishedRoutine, $unfinishedStartedAt, null, $unfinishedSets);

        return $this;
    }

    /*
     * 수업일지 (08). 마이피티, 수업일지확인, 트레이너 수업 진행 중, 임시저장 내역, 전체 일정, 회원 상세 PT 내역 화면 값이다.
     *   이지훈의 김민수 지난 수업 4개 (최근 것부터 Figma 5월 12일, 9일, 7일, 5일): 하체, 등, 가슴, 하체 일지를 수업 30분 뒤에 작성했다 (LEE_JIHOON_PAST_JOURNALS).
     *     9일, 7일, 5일 루틴은 관리자가 지운 루틴이다. 지운 루틴도 일지에서 이름과 부위가 보이고, 회원 루틴확인 카드와 트레이너 회원 루틴 목록(09)은 바뀌지 않는다
     *   오늘 08:00 박지영 (작성, 상체), 10:00 이수민 (작성 전, 전신): 시더를 돌린 시각에 끝나 완료인 수업에만 둔다. 두 회원 루틴은 김민수가 미리 써 두었다
     *   오늘 19:00 이지훈 (진행 중): 48분 20초 전에 하체 집중 루틴(상급)으로 시작해 레그 컬 SET 3 차례다. 임시저장 3개가 있다.
     *     시작 시각이 어제가 되는 자정 직후에는 오늘 0시에, 그 사이에 김민수가 끝낸 수업이 있으면 그 수업이 끝난 시각에 시작한 것으로 두고
     *     임시저장도 그보다 앞서지 않는다 (09 루틴 진행과 같다)
     */
    public function createLessonJournals()
    {
        $kimMinsu = $this->trainers['김민수'];
        collect(self::UPPER_BODY_EXERCISES)->each(fn (array $exercise) => Exercise::query()->create($exercise));
        $focusedRoutine = $this->routines['하체 집중 루틴 ' . RoutineDifficulty::ADVANCED];
        $todayLessonOf = fn (string $userName) => Lesson::query()
            ->where('center_user_id', $this->centerUsers[$userName]->id)
            ->where('trainer_id', $kimMinsu->id)
            ->scheduledOn(today()->toDateString())
            ->sole();

        $pastLessons = Lesson::query()
            ->where('center_user_id', $this->centerUsers['이지훈']->id)
            ->where('trainer_id', $kimMinsu->id)
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->take(count(self::LEE_JIHOON_PAST_JOURNALS))
            ->get();

        foreach (self::LEE_JIHOON_PAST_JOURNALS as $index => [$deletedRoutineTitle, $bodyPart, $review, $records]) {
            $lesson = $pastLessons[$index];
            $routine = $deletedRoutineTitle === null ? $focusedRoutine : $this->createDeletedRoutine($deletedRoutineTitle, $bodyPart, $records, Carbon::parse($lesson->started_at));

            $this->createLessonJournal($lesson, $routine, $records, $review, Carbon::parse($lesson->ended_at)->addMinutes(30));
        }

        $parkJiyoungRoutine = $this->createUserRoutine('박지영', '상체 기초 루틴', BodyPart::UPPER, ['벤치프레스', '랫풀다운', '시티드로우'], [[RoutineSetType::WARMUP, 30, 12], [RoutineSetType::MAIN, 40, 10], [RoutineSetType::MAIN, 45, 8]], now()->subDays(20));
        $parkJiyoungLesson = $todayLessonOf('박지영');

        if ($parkJiyoungLesson->status === LessonStatus::COMPLETED) {
            $endedAt = Carbon::parse($parkJiyoungLesson->ended_at);
            // 수업이 끝나고 20분 뒤에 썼다. 시더를 그 전에 돌리면 끝난 시각과 지금 사이다
            $writtenAt = $endedAt->copy()->addSeconds(min(20 * 60, intdiv((int) $endedAt->diffInSeconds(now()), 2)));
            $records = $this->getRoutineRecords($parkJiyoungRoutine, [], ['벤치프레스' => '바를 내릴 때 팔꿈치가 너무 벌어지지 않게 45도를 유지해 주세요.']);

            $this->createLessonJournal($parkJiyoungLesson, $parkJiyoungRoutine, $records, '상체 루틴을 잘 따라오셨어요. 다음 수업에는 벤치프레스 무게를 5kg 올려볼게요.', $writtenAt);
        }

        // 화면 부위 "다이어트" 는 부위 값이 아니어서 전신으로 둔다
        $leeSuminRoutine = $this->createUserRoutine('이수민', '다이어트 전신 루틴', BodyPart::FULL_BODY, ['바벨 백 스쿼트', '랫풀다운', '벤치프레스'], [[RoutineSetType::WARMUP, 40, 15], [RoutineSetType::MAIN, 50, 12], [RoutineSetType::MAIN, 50, 12]], now()->subDays(14));
        $leeSuminLesson = $todayLessonOf('이수민');

        if ($leeSuminLesson->status === LessonStatus::COMPLETED) {
            $this->createLessonJournal($leeSuminLesson, $leeSuminRoutine, $this->getRoutineRecords($leeSuminRoutine), null, null);
        }

        $this->startLeeJihoonTodayLesson($todayLessonOf('이지훈'), $focusedRoutine);

        return $this;
    }

    /*
     * 대시보드 방금 작성된 수업 일지 카드 4행 (03). 그 회원의 그 트레이너 완료 수업 가운데 가장 최근 수업에 지금 기준 12분 전, 1시간 전, 2시간 전, 3시간 전에 작성한 일지다.
     * 그 수업은 지난 수업이라 이용권 진행 횟수(대표 회원 표 "18/24 진행" 등)가 바뀌지 않는다.
     * 칩 두 번째 값(스쿼트, 등, 안정성, 재활)은 운동 기록 첫 행의 운동 이름이고(정해야할것 03-D), 운동 라이브러리에 보이지 않게 관리자가 지운 운동이다.
     * 그 운동이 든 루틴도 회원 루틴 화면에 보이지 않게 관리자가 지운 루틴으로 둔다 (08 이지훈 지난 일지와 같다).
     * 빠지는 것 확인용으로 김민수의 짐무드 선릉점 오하늘 수업 일지를 이번 주 앞 일요일 새벽 수업에 5분 전 작성으로 둔다 (작성 전 일지는 08 시더의 오늘 19:00 이지훈 진행 중 수업이 있다).
     * 15 미작성 알림이 쓰지 않은 김민수 수업을 고르기 전에 만든다
     */
    public function createDashboardJournals()
    {
        collect(self::DASHBOARD_JOURNAL_EXERCISES)->each(fn (string $part, string $name) => Exercise::query()->create(['name' => $name, 'equipment' => null, 'part' => $part])->delete());
        $gangnam = $this->centers['강남점'];

        foreach (self::DASHBOARD_JOURNALS as [$trainerName, $userName, $bodyPart, $minutesAgo, $review, $sets]) {
            $writtenAt = now()->subMinutes($minutesAgo);
            $lesson = Lesson::query()
                ->where('center_id', $gangnam->id)
                ->where('center_user_id', $this->centerUsers[$userName]->id)
                ->where('trainer_id', $this->trainers[$trainerName]->id)
                ->where('status', LessonStatus::COMPLETED)
                ->where('ended_at', '<=', $writtenAt->format('Y-m-d H:i:s'))
                ->whereDoesntHave('journal')
                ->latest('scheduled_started_at')
                ->firstOrFail();
            $records = collect($sets)->map(fn (array $exerciseSets) => [null, $exerciseSets])->all();
            $routine = $this->createDeletedRoutine(BodyPart::getLabel($bodyPart) . ' 루틴', $bodyPart, $records, Carbon::parse($lesson->started_at), $trainerName, $this->centerUsers[$userName]);

            $this->createLessonJournal($lesson, $routine, $records, $review, $writtenAt);
        }

        $seolleungUser = CenterUser::query()->where('center_id', $this->centers['짐무드 선릉점']->id)->where('name', '오하늘')->sole();
        $seolleungTicket = $seolleungUser->ptTickets()->sole();
        $startedAt = $this->getFreeStartAtOrBefore($seolleungTicket->trainer_id, Weekday::getMonday(today())->subDay()->setTime(5, 0), 60);
        // 오늘 05:00 수업(08 시더)보다 앞 수업이라 1회차이고 오늘 수업은 2회차가 된다
        $seolleungTicket->lessons()->update(['round' => 2]);
        $seolleungLesson = $this->createLesson($seolleungTicket, 1, $startedAt, LessonStatus::COMPLETED);
        $records = ['바벨 백 스쿼트' => [null, [[40, 12], [50, 10], [50, 10]]]];
        $routine = $this->createDeletedRoutine('하체 기본 루틴', BodyPart::LOWER, $records, $startedAt, '김민수', $seolleungUser);
        $this->createLessonJournal($seolleungLesson, $routine, $records, '선릉점 첫 수업이에요. 하체 기본 자세를 익혔어요.', now()->subMinutes(5));

        return $this;
    }

    /*
     * 센터 보유 기구 (09, 정해야할것 09-A). 운동을 모두 만든 뒤 센터마다 지우지 않은 운동을 모두 넣는다 (보유 기구를 만든 마이그레이션이 그때 있던 센터에 한 것과 같다).
     * 강남점만 상체 운동 셋(바벨컬, 체스트프레스, 딥스)을 빼서 트레이너앱 기구 라이브러리에서 가져오기와 대표 웹 보유 기구 탭의 미보유 운동을 볼 수 있게 한다
     */
    public function createCenterExercises()
    {
        $exercises = Exercise::query()->get();
        $gangnamMissingNames = ['바벨컬', '체스트프레스', '딥스'];

        collect($this->centers)->each(fn (Center $center, string $centerName) => $center->addExercises(
            $exercises
                ->reject(fn (Exercise $exercise) => $centerName === '강남점' && in_array($exercise->name, $gangnamMissingNames, true))
                ->pluck('id')
        ));

        return $this;
    }

    /*
     * 오늘 19:00 이지훈 수업을 하체 집중 루틴으로 시작한 진행 중 모습 (수업 진행 중 화면 48분 20초, 레그 컬 SET 3 차례, 임시저장 내역 시트 3개).
     * 시작 시각은 오늘 0시보다, 김민수가 오늘 이미 끝낸 수업(05:00 선릉점, 08:00 박지영, 10:00 이수민)이 끝난 시각보다 앞서지 않는다 (한 트레이너의 실제 수업 시각이 겹치지 않는다)
     */
    private function startLeeJihoonTodayLesson(Lesson $lesson, Routine $routine): void
    {
        $lastEndedAt = Lesson::query()
            ->where('trainer_id', $lesson->trainer_id)
            ->where('status', LessonStatus::COMPLETED)
            ->scheduledOn(today()->toDateString())
            ->max('ended_at');
        $startedAt = now()->subSeconds(self::IN_PROGRESS_LESSON_SECONDS)->max(today())->max(Carbon::parse($lastEndedAt ?? today()))->copy();
        $lesson->update(['status' => LessonStatus::IN_PROGRESS, 'started_at' => $startedAt->format('Y-m-d H:i:s')]);

        $journal = $this->createLessonJournal($lesson, $routine, $this->getRoutineRecords($routine, self::IN_PROGRESS_LESSON_SET_COUNTS), null, null);
        $journalExercises = $journal->exercises()->with('exercise')->ordered()->get();

        foreach (self::IN_PROGRESS_LESSON_DRAFTS as [$secondsAgo, $comments]) {
            $savedAt = now()->subSeconds($secondsAgo)->max($startedAt)->copy();

            LessonJournalDraft::factory()->create([
                'lesson_journal_id' => $journal->id,
                'content' => [
                    'review' => null,
                    'exercises' => $journalExercises->map(fn (LessonJournalExercise $journalExercise) => [
                        'id' => $journalExercise->id,
                        'comment' => $comments[$journalExercise->exercise->name] ?? null,
                    ])->all(),
                ],
                'created_at' => $savedAt,
                'updated_at' => $savedAt,
            ]);
        }
    }

    /*
     * 수업을 시작하고 세트를 기록한 일지. $records([운동 이름 => [코멘트, 기록한 세트 [무게, 횟수]]])의 운동마다 일지 운동 행을 순서대로 만든다.
     * 수업 루틴에 그 운동이 있으면 그 구성 운동을, 기록한 세트는 같은 순서의 루틴 세트를 가리킨다. 루틴에 없는 운동(수업 중 루틴에 더했다가 뺀 운동)은 비워 둔다.
     * 세트 완료 시각은 수업 시작과 끝(진행 중이면 지금) 사이에 고르게 둔다
     */
    private function createLessonJournal(Lesson $lesson, Routine $routine, array $records, ?string $review, ?Carbon $writtenAt): LessonJournal
    {
        $startedAt = Carbon::parse($lesson->started_at);
        $recordedUntil = $lesson->ended_at === null ? now() : Carbon::parse($lesson->ended_at);
        // 관리자가 지운 운동(03 대시보드 일지 칩 운동)도 일지에 남는다
        $exercises = Exercise::withTrashed()->get()->keyBy('name');
        $routineExercises = $routine->routineExercises()->with(['exercise', 'routineSets' => fn ($routineSetQuery) => $routineSetQuery->ordered()])->ordered()->get();
        $setCount = collect($records)->sum(fn (array $record) => count($record[1]));
        $setNumber = 0;

        $journal = LessonJournal::factory()->create([
            'lesson_id' => $lesson->id,
            'routine_id' => $routine->id,
            'body_part' => $routine->body_part,
            'review' => $review,
            // 작성완료는 저장과 보내기를 한 번에 해서 저장한 시각과 같다
            'saved_at' => $writtenAt?->format('Y-m-d H:i:s'),
            'written_at' => $writtenAt?->format('Y-m-d H:i:s'),
            'created_at' => $startedAt,
            'updated_at' => $writtenAt ?? $startedAt,
        ]);

        foreach (array_keys($records) as $index => $exerciseName) {
            [$comment, $sets] = $records[$exerciseName];
            $routineExercise = $routineExercises->first(fn (RoutineExercise $routineExercise) => $routineExercise->exercise->name === $exerciseName);

            $journalExercise = LessonJournalExercise::factory()->create([
                'lesson_journal_id' => $journal->id,
                'routine_exercise_id' => $routineExercise?->id,
                'exercise_id' => $exercises[$exerciseName]->id,
                'comment' => $comment,
                'order' => $index + 1,
                'created_at' => $startedAt,
                'updated_at' => $writtenAt ?? $startedAt,
            ]);

            foreach ($sets as $setIndex => [$weight, $reps]) {
                $setNumber++;
                $completedAt = $startedAt->copy()->addSeconds(intdiv((int) $startedAt->diffInSeconds($recordedUntil) * $setNumber, $setCount + 1));

                LessonJournalSet::factory()->create([
                    'lesson_journal_exercise_id' => $journalExercise->id,
                    'routine_set_id' => $routineExercise?->routineSets->get($setIndex)?->id,
                    'weight' => $weight,
                    'reps' => $reps,
                    'created_at' => $completedAt,
                    'updated_at' => $completedAt,
                ]);
            }
        }

        return $journal;
    }

    // 루틴 구성 운동마다 [코멘트, 목표값 그대로 기록한 앞 세트 [무게, 횟수]] (수업 기록). $setCounts 는 운동 순서대로 기록한 세트 수이고 비어 있으면 모든 세트다
    private function getRoutineRecords(Routine $routine, array $setCounts = [], array $comments = []): array
    {
        return $routine->routineExercises()
            ->with(['exercise', 'routineSets' => fn ($routineSetQuery) => $routineSetQuery->ordered()])
            ->ordered()
            ->get()
            ->values()
            ->mapWithKeys(fn (RoutineExercise $routineExercise, int $index) => [$routineExercise->exercise->name => [
                $comments[$routineExercise->exercise->name] ?? null,
                $routineExercise->routineSets
                    ->take($setCounts[$index] ?? $routineExercise->routineSets->count())
                    ->map(fn (RoutineSet $routineSet) => [(float) $routineSet->weight, $routineSet->reps])
                    ->all(),
            ]])
            ->all();
    }

    /*
     * 지난 수업에 쓰고 관리자가 지운 루틴 (08 이지훈, 03 대시보드 일지 회원). 구성 운동과 세트는 그 수업에 기록한 값이고, 수업 1주 전에 썼다.
     * 트레이너와 회원을 주지 않으면 김민수가 이지훈에게 쓴 루틴이다
     */
    private function createDeletedRoutine(string $title, string $bodyPart, array $records, Carbon $lessonStartedAt, string $trainerName = '김민수', ?CenterUser $centerUser = null): Routine
    {
        $exercises = Exercise::withTrashed()->get()->keyBy('name');
        $routineExercises = collect($records)
            ->map(fn (array $record, string $exerciseName) => [
                $exercises[$exerciseName],
                collect($record[1])->map(fn (array $set, int $setIndex) => [$setIndex === 0 ? RoutineSetType::WARMUP : RoutineSetType::MAIN, ...$set])->all(),
                [],
            ])
            ->values()
            ->all();

        return $this->createRoutine($trainerName, [
            'center_user_id' => ($centerUser ?? $this->centerUsers['이지훈'])->id,
            'title' => $title,
            'body_part' => $bodyPart,
            'difficulty' => RoutineDifficulty::BEGINNER,
            'deleted_at' => now()->subHour(),
        ], $routineExercises, $lessonStartedAt->copy()->subWeek());
    }

    // 김민수가 이지훈이 아닌 회원에게 써 둔 저장한 루틴 (08). 운동마다 같은 세트 [분류, 무게, 횟수] 다
    private function createUserRoutine(string $userName, string $title, string $bodyPart, array $exerciseNames, array $sets, Carbon $createdAt): Routine
    {
        $exercises = Exercise::query()->get()->keyBy('name');

        return $this->createRoutine('김민수', [
            'center_user_id' => $this->centerUsers[$userName]->id,
            'title' => $title,
            'body_part' => $bodyPart,
            'difficulty' => RoutineDifficulty::BEGINNER,
        ], collect($exerciseNames)->map(fn (string $exerciseName) => [$exercises[$exerciseName], $sets, []])->all(), $createdAt);
    }

    /*
     * 시간표보기_회원 Figma 마감 칸 (이지원 강남점, 60분). 회원 이름은 화면에 없어 07 일정 예시 회원 가운데 그 시각에 다른 일정이 없는 회원을 고르고,
     * 모두 일정이 있으면 노수민이다. 회원마다 이지원 PT 20회 이용권 하나로 시각 순서대로 회차를 매긴다
     */
    private function createLeeJiwonWeekLessons(): void
    {
        $tickets = [];
        $startedAts = collect(self::LEE_JIWON_WEEK_LESSONS)
            ->map(fn (array $lesson) => Weekday::getDateInWeek($lesson[0], today())->setTimeFromTimeString($lesson[1]))
            ->sort();

        foreach ($startedAts as $startedAt) {
            $range = [$startedAt->format('Y-m-d H:i:s'), $startedAt->copy()->addHour()->format('Y-m-d H:i:s')];
            $userName = collect(['박민지', '지은경', '이승재', '정인범', '우돌석'])
                ->first(fn (string $name) => !PtBooking::hasUserScheduleOverlapping($this->centerUsers[$name]->id, ...$range), '노수민');

            $tickets[$userName] ??= $this->createPtTicket($userName, '이지원', 'PT 20회', 20, 1800000, Weekday::getMonday(today())->subWeeks(2), today()->addMonths(7), 0);
            $ticket = $tickets[$userName];

            $this->createLesson($ticket, $ticket->getUsedCount() + 1, $startedAt, $this->getTodayLessonStatus($startedAt));
        }
    }

    /*
     * 이지훈 이지원 무료 체험 승인 (신청내역 승인 카드). 수업 하루 전에 수락했고(수업이 시더를 돌린 시각보다 앞이면 지금 기준 하루 전), 그 하루 전에 신청했다.
     * 이용권은 수락(07)과 같은 함수로 만든다 (무료 체험 상품 값, 시작일은 수락한 날)
     */
    private function createAcceptedTrialBooking(CenterUser $centerUser, Carbon $startedAt): void
    {
        $product = $this->ptProducts['이지원 PT 무료 체험'];
        $respondedAt = $startedAt->copy()->min(now())->subDay();

        $ptBooking = $this->createPtBooking($centerUser, '이지원', $startedAt, [
            'pt_product_id' => $product->id,
            'product_name' => $product->name,
            'status' => PtBookingStatus::ACCEPTED,
            'created_at' => $respondedAt->copy()->subDay(),
            'responded_at' => $respondedAt,
        ]);

        $ticket = PtTicket::createForBooking($ptBooking, $product, $respondedAt);
        // 수락할 때 만든 이용권이다 (createForBooking 은 지금 시각에 만든다)
        $ticket->update(['created_at' => $respondedAt, 'updated_at' => $respondedAt]);
        $ptBooking->update(['pt_ticket_id' => $ticket->id]);

        $this->createLesson($ticket, 1, $startedAt, $this->getTodayLessonStatus($startedAt))->update(['pt_booking_id' => $ptBooking->id]);
    }

    private function createAvailability(string $trainerName, Center $center, string $day, string $startTime, string $endTime, string $repeatType, Carbon $startedOn, Carbon $endedOn): Availability
    {
        return Availability::factory()->at($day, $startTime, $endTime)->create([
            'trainer_id' => $this->trainers[$trainerName]->id,
            'center_id' => $center->id,
            'repeat_type' => $repeatType,
            'slot_minutes' => 60,
            'started_on' => $startedOn->toDateString(),
            'ended_on' => $endedOn->toDateString(),
        ]);
    }

    // 60분 예약 신청. 상태를 주지 않으면 대기다. $attributes 에 신청 시각(created_at)을 넣는다
    private function createPtBooking(CenterUser $centerUser, string $trainerName, Carbon $scheduledStartedAt, array $attributes): PtBooking
    {
        return PtBooking::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $this->trainers[$trainerName]->id,
            'lesson_minutes' => 60,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            'status' => PtBookingStatus::PENDING,
            ...$attributes,
            'updated_at' => $attributes['responded_at'] ?? $attributes['canceled_at'] ?? $attributes['created_at'],
        ]);
    }

    /*
     * 그 트레이너, 그 센터 가능시간에서 내일부터 2주 안의 가장 이른 빈 시작 시각 (60분 수업). 그 회원의 다른 일정, 피할 시간([시작, 끝] 글자)과 겹치는 시각은 건너뛴다.
     * 회원 예약 일정의 날짜 칸(7일) 밖일 수 있다 (일요일 밤에 돌리면 선릉점 일요일 신청이 7일 뒤다)
     */
    private function findFreeSlot(Trainer $trainer, Center $center, CenterUser $centerUser, array $avoidRanges = []): Carbon
    {
        foreach (range(1, 14) as $offset) {
            $date = today()->addDays($offset);

            foreach (Availability::getFreeSlots($trainer, $center, $date, 60) as $time) {
                $startedAt = $date->copy()->setTimeFromTimeString($time);
                $range = [$startedAt->format('Y-m-d H:i:s'), $startedAt->copy()->addHour()->format('Y-m-d H:i:s')];
                $isAvoided = collect($avoidRanges)->contains(fn (array $avoidRange) => $range[0] < $avoidRange[1] && $avoidRange[0] < $range[1]);

                if (!$isAvoided && !PtBooking::hasUserScheduleOverlapping($centerUser->id, ...$range)) {
                    return $startedAt;
                }
            }
        }

        throw new RuntimeException("{$trainer->name} 트레이너의 빈 시간이 2주 안에 없습니다.");
    }

    // 원하는 시각부터 한 시간씩 앞당겨 그 트레이너에게 겹치는 수업(CANCELED 제외)이 없는 첫 시작 시각. 지난 완료 수업을 겹치지 않게 둔다
    private function getFreeStartAtOrBefore(int $trainerId, Carbon $wantedAt, int $minutes): Carbon
    {
        $startedAt = $wantedAt->copy();

        while (self::overlapsAny($startedAt, $minutes, Availability::getBusyRanges($trainerId, $startedAt, $startedAt->copy()->addMinutes($minutes)))) {
            $startedAt->subHour();
        }

        return $startedAt;
    }

    // 이 시각부터 $minutes 동안이 바쁜 시간([{started_at, ended_at}] 글자) 가운데 하나와 겹친다
    private static function overlapsAny(Carbon $startedAt, int $minutes, Collection $busyRanges): bool
    {
        $range = [$startedAt->format('Y-m-d H:i:s'), $startedAt->copy()->addMinutes($minutes)->format('Y-m-d H:i:s')];

        return $busyRanges->contains(fn (array $busy) => $range[0] < $busy['ended_at'] && $busy['started_at'] < $range[1]);
    }

    private function createOtherOwnerCenter(string $name, ?float $longitude, ?string $code = null): Center
    {
        $owner = Owner::factory()->create(['contact' => $this->nextContact()]);

        $center = Center::factory()->create([
            'owner_id' => $owner->id,
            'name' => $name,
            'code' => $code ?? Center::generateCode(),
            'latitude' => $longitude === null ? null : self::GANGNAM_STATION_LATITUDE,
            'longitude' => $longitude,
        ]);

        $owner->update(['center_id' => $center->id]);

        return $center;
    }

    // 모두 강남점 소속이라 강남점을 지금 센터로 두고 만든다
    private function createTrainer(string $name, string $gender, ?string $trainerCode = null): Trainer
    {
        return Trainer::factory()->create([
            'name' => $name,
            'contact' => $this->nextContact(),
            'gender' => $gender,
            'trainer_code' => $trainerCode ?? Trainer::generateTrainerCode(),
            'center_id' => $this->centers['강남점']->id,
        ]);
    }

    private function addCenterTrainer(string $trainerName, Center $center, string $status, Carbon $joinedOn): void
    {
        CenterTrainer::factory()->create([
            'center_id' => $center->id,
            'trainer_id' => $this->trainers[$trainerName]->id,
            'status' => $status,
            'joined_on' => $joinedOn->toDateString(),
        ]);
    }

    private function createCheckIn(string $userName, Carbon $checkedInAt, ?Carbon $checkedOutAt): CheckIn
    {
        return CheckIn::factory()->for($this->centerUsers[$userName])->at($checkedInAt, $checkedOutAt)->create();
    }

    // 오늘 그 시각. 시더를 그 시각 전에 돌리면 아직 오지 않은 시각이라 지금으로 둔다
    private function todayAtOrNow(int $hour, int $minute): Carbon
    {
        return today()->setTime($hour, $minute)->min(now());
    }

    private function createMembership(string $userName, string $name, int $months, int $price, Carbon $startedOn, Carbon $endedOn): Membership
    {
        $centerUser = $this->centerUsers[$userName];

        return Membership::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'name' => $name,
            'months' => $months,
            'price' => $price,
            'started_on' => $startedOn->toDateString(),
            'ended_on' => $endedOn->toDateString(),
        ]);
    }

    /*
     * PT 이용권과 담당 트레이너 연결, 지난 완료 수업을 같이 만든다. 이용권을 만든 시각(created_at)은 산 시각 $boughtAt 이고 주지 않으면 시작일이다
     * (03 대시보드 PT 등록 건수가 created_at 으로 세서 결제 내역의 결제 시각, 시작일과 맞춘다).
     * 완료 수업은 이번 주 앞 날(지난주 일요일, 월요일에 돌리면 어제)의 19:00 부터 사흘 간격으로 거슬러 올라가며 1회차부터 채운다.
     * 이번 주 일정(일정_트레이너)이 화면 칸 그대로 보이게 이번 주에 두지 않고, 그 트레이너의 다른 수업과 겹치면 한 시간씩 앞당긴다
     */
    private function createPtTicket(
        string $userName,
        string $trainerName,
        string $name,
        int $lessonCount,
        int $price,
        Carbon $startedOn,
        Carbon $expiredOn,
        int $completedCount,
        string $source = TrainerUserSource::TICKET,
        ?PtProduct $ptProduct = null,
        ?Carbon $boughtAt = null,
    ): PtTicket {
        $centerUser = $this->centerUsers[$userName];
        $trainer = $this->trainers[$trainerName];

        $ticket = PtTicket::factory()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_product_id' => $ptProduct?->id,
            'name' => $name,
            'type' => PtProductType::NORMAL,
            'lesson_count' => $lessonCount,
            'lesson_minutes' => 60,
            'price' => $price,
            'started_on' => $startedOn->toDateString(),
            'expired_on' => $expiredOn->toDateString(),
            'created_at' => $boughtAt ?? $startedOn,
            'updated_at' => $boughtAt ?? $startedOn,
        ]);

        TrainerUser::query()->firstOrCreate(
            ['trainer_id' => $trainer->id, 'center_user_id' => $centerUser->id],
            ['source' => $source, 'created_at' => $startedOn->copy()->setTime(9, 0), 'updated_at' => $startedOn->copy()->setTime(9, 0)],
        );

        // 만료된 이용권은 만료일 전에 수업을 마친 것으로 둔다
        $lastCompletedOn = $expiredOn->copy()->startOfDay()->min(Weekday::getMonday(today())->subDay())->copy();

        for ($round = 1; $round <= $completedCount; $round++) {
            $wantedAt = $lastCompletedOn->copy()->subDays(($completedCount - $round) * 3)->setTime(19, 0);
            $this->createLesson($ticket, $round, $this->getFreeStartAtOrBefore($trainer->id, $wantedAt, 60), LessonStatus::COMPLETED);
        }

        return $ticket;
    }

    // 1회 이용권 (결제 내역 "1회 PT", 김민수 "1회 PT권"). 유효 기간은 1회 PT권 상품처럼 12개월이다. 산 시각을 주지 않으면 시작한 시각에 샀다
    private function createSinglePtTicket(string $userName, string $trainerName, string $name, int $price, Carbon $startedAt, ?PtProduct $ptProduct = null, ?Carbon $boughtAt = null): PtTicket
    {
        return $this->createPtTicket($userName, $trainerName, $name, 1, $price, $startedAt->copy(), $startedAt->copy()->addMonths(12), 0, TrainerUserSource::TICKET, $ptProduct, $boughtAt ?? $startedAt->copy());
    }

    // PT 결제. 11 대표 회원 등록처럼 금액, 상품명, 트레이너는 이용권 값이다
    private function createPtPayment(PtTicket $ticket, Carbon $paidAt, string $method, int $installmentMonths): Payment
    {
        return Payment::factory()->create([
            'center_id' => $ticket->center_id,
            'center_user_id' => $ticket->center_user_id,
            'trainer_id' => $ticket->trainer_id,
            'pt_ticket_id' => $ticket->id,
            'product_name' => $ticket->name,
            'amount' => $ticket->price,
            'method' => $method,
            'installment_months' => $installmentMonths,
            'paid_at' => $paidAt->format('Y-m-d H:i:s'),
        ]);
    }

    private function createMembershipPayment(Membership $membership, Carbon $paidAt, string $method): Payment
    {
        return Payment::factory()->create([
            'center_id' => $membership->center_id,
            'center_user_id' => $membership->center_user_id,
            'membership_id' => $membership->id,
            'product_name' => $membership->name,
            'amount' => $membership->price,
            'method' => $method,
            'installment_months' => 0,
            'paid_at' => $paidAt->format('Y-m-d H:i:s'),
        ]);
    }

    /*
     * 수업을 마치고 결제한 1회 PT. 수업은 결제 두 시간 전 정각에 시작해 결제 전에 끝났다 (결제가 시더를 돌린 시각보다 앞이면 수업도 앞이다).
     * 그 트레이너의 다른 수업과 겹치면 한 시간씩 앞당긴다. 남은 횟수가 없어 회원 상태와 지금 이용권이 바뀌지 않는다
     */
    private function createUsedSinglePtPayment(string $userName, string $trainerName, int $price, Carbon $paidAt, string $method, int $installmentMonths = 0): void
    {
        $lessonStartedAt = $this->getFreeStartAtOrBefore($this->trainers[$trainerName]->id, $paidAt->copy()->subHours(2)->startOfHour(), 60);
        // 수업을 마치고 결제해 결제 시각에 산 이용권으로 둔다 (03 PT 등록 건수와 결제 내역이 같은 날로 센다)
        $ticket = $this->createSinglePtTicket($userName, $trainerName, '1회 PT', $price, $lessonStartedAt, null, $paidAt);

        $this->createPtPayment($ticket, $paidAt, $method, $installmentMonths);
        $this->createLesson($ticket, 1, $lessonStartedAt, LessonStatus::COMPLETED);
    }

    // 결제 내역 표 마지막 행(송예진, 사흘 전 10:00). 다른 결제는 이보다 앞에 두어 표 첫 페이지가 화면 8행 그대로다
    private function getPaymentBoardLastRowAt(): Carbon
    {
        return today()->subDays(3)->setTime(10, 0);
    }

    // 그 시각에 시작한 수업의 상태. 시더를 돌린 시각에 끝나 있으면 완료, 아니면 예정이다 (완료 수업이 돌린 시각보다 뒤에 생기지 않게. 오늘 일정, 07 이번 주 수업)
    private function getTodayLessonStatus(Carbon $scheduledStartedAt): string
    {
        return $scheduledStartedAt->copy()->addMinutes(self::COMPLETED_LESSON_MINUTES)->lt(now()) ? LessonStatus::COMPLETED : LessonStatus::SCHEDULED;
    }

    private function createLesson(PtTicket $ticket, int $round, Carbon $scheduledStartedAt, string $status): Lesson
    {
        $isCompleted = $status === LessonStatus::COMPLETED;

        return Lesson::factory()->create([
            'center_id' => $ticket->center_id,
            'center_user_id' => $ticket->center_user_id,
            'trainer_id' => $ticket->trainer_id,
            'pt_ticket_id' => $ticket->id,
            'round' => $round,
            'scheduled_started_at' => $scheduledStartedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $scheduledStartedAt->copy()->addMinutes($ticket->lesson_minutes)->format('Y-m-d H:i:s'),
            'started_at' => $isCompleted ? $scheduledStartedAt->format('Y-m-d H:i:s') : null,
            'ended_at' => $isCompleted ? $scheduledStartedAt->copy()->addMinutes(self::COMPLETED_LESSON_MINUTES)->format('Y-m-d H:i:s') : null,
            'status' => $status,
        ]);
    }

    /*
     * 그 트레이너가 쓴 루틴. 회원은 center_user_id 를 주지 않으면 이지훈이다. 구성 운동은 [Exercise, 세트 [분류, 무게, 횟수] 목록, 세트 간 설정] 이고 배열 순서대로 순서를 1 부터 매긴다.
     * 부위, 목표 시간을 주지 않으면 하체 45분, 저장한 일지다
     */
    private function createRoutine(string $trainerName, array $attributes, array $routineExercises, Carbon $createdAt): Routine
    {
        $timestamps = ['created_at' => $createdAt, 'updated_at' => $createdAt];

        $routine = Routine::factory()->create([
            'center_user_id' => $this->centerUsers['이지훈']->id,
            'trainer_id' => $this->trainers[$trainerName]->id,
            'body_part' => BodyPart::LOWER,
            'target_minutes' => 45,
            'is_draft' => 0,
            ...$attributes,
            ...$timestamps,
        ]);

        foreach ($routineExercises as $index => [$exercise, $sets, $settings]) {
            $routineExercise = RoutineExercise::factory()->create([
                'routine_id' => $routine->id,
                'exercise_id' => $exercise->id,
                'order' => $index + 1,
                ...$settings,
                ...$timestamps,
            ]);

            foreach ($sets as $setIndex => [$type, $weight, $reps]) {
                RoutineSet::factory()->create([
                    'routine_exercise_id' => $routineExercise->id,
                    'order' => $setIndex + 1,
                    'type' => $type,
                    'weight' => $weight,
                    'reps' => $reps,
                    ...$timestamps,
                ]);
            }
        }

        return $routine;
    }

    // 운동 기록과 마친 세트 ([RoutineSet, 완료 시각] 목록). 실제 값은 목표값과 같고 바벨 백 스쿼트 SET 2 만 70kg 8회다
    private function createWorkout(Routine $routine, Carbon $startedAt, ?Carbon $endedAt, $completedSets): Workout
    {
        $workout = Workout::factory()->create([
            'routine_id' => $routine->id,
            'started_at' => $startedAt->format('Y-m-d H:i:s'),
            'ended_at' => $endedAt?->format('Y-m-d H:i:s'),
            'created_at' => $startedAt,
            'updated_at' => $endedAt ?? $startedAt,
        ]);

        foreach ($completedSets as [$routineSet, $completedAt]) {
            $routineExercise = $routineSet->routineExercise;
            $isSquatSecondSet = $routineExercise->exercise->name === '바벨 백 스쿼트' && $routineSet->order === 2;

            WorkoutSet::factory()->create([
                'workout_id' => $workout->id,
                'routine_set_id' => $routineSet->id,
                'exercise_id' => $routineExercise->exercise_id,
                'weight' => $routineSet->weight,
                'reps' => $isSquatSecondSet ? 8 : $routineSet->reps,
                'created_at' => $completedAt,
                'updated_at' => $completedAt,
            ]);
        }

        return $workout;
    }

    /*
     * 그 센터 대표가 쓴 글 (13). 분류를 주지 않으면 공지이고, 게시 시각(published_at)을 주지 않으면 임시저장이다.
     * 작성 시각을 주지 않으면 게시 시각에 썼다
     */
    private function createNotice(Center $center, array $attributes, ?Carbon $createdAt = null): Notice
    {
        $createdAt ??= $attributes['published_at'];
        $formatDateTime = fn (?Carbon $dateTime) => $dateTime?->format('Y-m-d H:i:s');
        $formatDate = fn (?Carbon $date) => $date?->toDateString();

        return Notice::factory()->create([
            'center_id' => $center->id,
            'owner_id' => $center->owner_id,
            'type' => NoticeType::NOTICE,
            ...$attributes,
            'published_at' => $formatDateTime($attributes['published_at'] ?? null),
            'pushed_at' => $formatDateTime($attributes['pushed_at'] ?? null),
            'started_on' => $formatDate($attributes['started_on'] ?? null),
            'ended_on' => $formatDate($attributes['ended_on'] ?? null),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /*
     * 글 조회 기록 (13 NoticeView). [글, 본 계정 종류(User, Trainer), 조회수, 첫 날, 끝 날] 마다 조회를 날마다 고르게 나눈다.
     * 하루 한 번 규칙(unique)을 지키려고 날마다 조회용 계정을 첫 계정부터 차례로 쓴다. 조회용 계정 수는 계정 종류마다 하루 조회수의 가장 큰 값이다.
     * 수천 행이라 한 번에 넣는다 (TestSeederDatesTest 가 시더를 여러 번 돌린다)
     */
    private function createNoticeViews(array $viewPlans): void
    {
        $plans = collect($viewPlans)->map(fn (array $plan) => [
            'notice' => $plan[0],
            'account_class' => $plan[1],
            'account_type' => app($plan[1])->getMorphClass(),
            'daily_counts' => self::spreadOverDays($plan[2], $plan[3], $plan[4]),
        ]);
        $getMaxDailyCount = fn (string $accountClass) => $plans->where('account_class', $accountClass)->map(fn (array $plan) => max($plan['daily_counts']))->max() ?? 0;

        $viewerIds = [
            User::class => $this->createViewerUsers($getMaxDailyCount(User::class)),
            Trainer::class => $this->createViewerTrainers($getMaxDailyCount(Trainer::class)),
        ];

        $plans
            ->flatMap(fn (array $plan) => collect($plan['daily_counts'])->flatMap(fn (int $count, string $viewedOn) => collect(array_slice($viewerIds[$plan['account_class']], 0, $count))
                ->map(fn (int $accountId) => [
                    'notice_id' => $plan['notice']->id,
                    'account_type' => $plan['account_type'],
                    'account_id' => $accountId,
                    'viewed_on' => $viewedOn,
                ])))
            ->chunk(self::INSERT_CHUNK_SIZE)
            ->each(fn (Collection $chunk) => NoticeView::query()->insert($chunk->values()->all()));
    }

    // 조회수를 첫 날부터 끝 날까지 날마다 고르게 나눈 [날짜 => 조회수]. 나눠 떨어지지 않는 나머지는 앞 날부터 하나씩 더한다
    private static function spreadOverDays(int $count, Carbon $firstDay, Carbon $lastDay): array
    {
        $days = collect(CarbonPeriod::create($firstDay->copy()->startOfDay(), $lastDay->copy()->startOfDay()))->map(fn (Carbon $day) => $day->toDateString());
        $dailyCount = intdiv($count, $days->count());
        $remainder = $count % $days->count();

        return $days->mapWithKeys(fn (string $day, int $index) => [$day => $dailyCount + ($index < $remainder ? 1 : 0)])->all();
    }

    /*
     * 조회수용 회원 계정 (13 NoticeView SEEDER). 명부 행과 지금 센터가 없어 센터 회원 수, 대표 숫자 카드, 트레이너 회원 목록,
     * 게시 알림 받는 사람, 03 대시보드 값에 들지 않는다 (관리자 회원 목록에는 나온다). 수백 명이라 한 번에 넣는다
     */
    private function createViewerUsers(int $count): array
    {
        if ($count === 0) {
            return [];
        }

        $lastUserId = User::withTrashed()->max('id');
        $joinedAt = today()->subDays(60)->format('Y-m-d H:i:s');

        collect(range(1, $count))
            ->map(fn (int $number) => [
                'name' => "소식 조회 회원 {$number}",
                'contact' => $this->nextContact(),
                'center_id' => null,
                'terms_agreed_at' => $joinedAt,
                'created_at' => $joinedAt,
                'updated_at' => $joinedAt,
            ])
            ->chunk(self::INSERT_CHUNK_SIZE)
            ->each(fn (Collection $chunk) => User::query()->insert($chunk->values()->all()));

        return User::query()->where('id', '>', $lastUserId)->orderBy('id')->pluck('id')->all();
    }

    /*
     * 조회수용 트레이너 계정 (트레이너 대상 글의 조회). 소속과 지금 센터가 없어 센터 트레이너 수, 대표 트레이너 관리, 회원앱 트레이너 탐색,
     * 게시 알림 받는 사람에 들지 않는다 (관리자 트레이너 목록에는 나온다)
     */
    private function createViewerTrainers(int $count): array
    {
        $joinedAt = today()->subDays(60);

        return collect($count === 0 ? [] : range(1, $count))
            ->map(fn (int $number) => Trainer::factory()->create([
                'name' => "소식 조회 트레이너 {$number}",
                'contact' => $this->nextContact(),
                'center_id' => null,
                'created_at' => $joinedAt,
                'updated_at' => $joinedAt,
            ])->id)
            ->all();
    }

    // 시더 계정끼리 겹치지 않는 휴대폰 번호 (010-1000-0001 부터)
    private function nextContact(): string
    {
        $this->contactSequence++;

        return '0101000' . str_pad((string) $this->contactSequence, 4, '0', STR_PAD_LEFT);
    }

    private function attachImage(Model $model, string $collection, string $imgPath): void
    {
        $model->addMediaFile(public_path($imgPath), $collection);
    }
}
