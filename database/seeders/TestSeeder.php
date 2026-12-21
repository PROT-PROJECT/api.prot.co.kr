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

class TestSeeder extends Seeder
{
    const BEACON_UUID = '3765E48C-57BD-463F-B609-16AB291A874E';

    const GANGNAM_STATION_LATITUDE = 37.497952;
    const GANGNAM_STATION_LONGITUDE = 127.027619;

    const NEARBY_CENTER_LONGITUDES = [
        '스트롱핏 강남점' => 127.032148,
        '바디핏 역삼' => 127.040074,
        '코어짐 선릉' => 127.048,
        'PT스튜디오 25' => 127.053661,
    ];

    const KIM_MINSU_MONTH_PAYMENT_COUNT = 12;
    const KIM_MINSU_MONTH_LESSON_COUNT = 68;

    const RECENT_PAYMENT_COUNT = 47;

    const SALES_CHANGE_RATE = 18.2;

    const COMPLETED_LESSON_MINUTES = 58;

    const GANGNAM_FACILITIES = ['PT룸', '샤워실', '사우나', '주차', '락커', 'GX'];

    const ROUTINE_SETS = [
        [RoutineSetType::WARMUP, 60, 12],
        [RoutineSetType::MAIN, 70, 10],
        [RoutineSetType::MAIN, 80, 8],
        [RoutineSetType::MAIN, 80, 6],
    ];

    const FOCUSED_LOWER_EXERCISES = ['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션', '카프 레이즈'];

    const TUESDAY_LOWER_EXERCISES = ['레그 프레스 45°', '레그 컬', '레그 익스텐션', '바벨 백 스쿼트', '덤벨 런지', '카프 레이즈'];

    const SQUAT_SETTINGS = [
        'rest_seconds' => 90,
        'tempo' => '2-0-1-0 (천천히 내림)',
        'target_rpe' => 8,
        'comment' => "무릎이 발끝을 넘지 않도록 주의\n평행까지만 천천히 내려가기\n코어에 힘 주고 허리 중립 유지",
    ];

    const TUESDAY_COMPLETED_SET_COUNT = 14;

    const KIM_MINSU_TODAY_LESSONS = ['08:00' => '박지영', '10:00' => '이수민', '14:00' => '정태호', '19:00' => '이지훈', '20:00' => '김다은', '21:00' => '최우진', '22:00' => '최우진', '23:00' => '최우진'];

    const LEE_JIHOON_PAST_LESSON_MINUTES = [58, 62, 55, 60];

    const LEE_JIHOON_CONSECUTIVE_CHECK_IN_DAYS = 12;
    const LEE_JIHOON_CHECK_IN_COUNT = 68;
    const LEE_JIHOON_COMPLETED_LESSON_COUNT = 42;

    const LEE_JIHOON_PAST_TRAINER = '조현우';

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

    const UPPER_BODY_EXERCISES = [
        ['name' => '랫풀다운', 'equipment' => '랫풀다운 머신', 'part' => BodyPart::BACK],
        ['name' => '시티드로우', 'equipment' => '시티드 로우 머신', 'part' => BodyPart::BACK],
        ['name' => '바벨컬', 'equipment' => 'EZ 바', 'part' => BodyPart::BACK],
        ['name' => '벤치프레스', 'equipment' => '플랫 벤치', 'part' => BodyPart::CHEST],
        ['name' => '체스트프레스', 'equipment' => '체스트프레스 머신', 'part' => BodyPart::CHEST],
        ['name' => '딥스', 'equipment' => '딥스 스테이션', 'part' => BodyPart::CHEST],
    ];

    const IN_PROGRESS_LESSON_SECONDS = 48 * 60 + 20;

    const IN_PROGRESS_LESSON_SET_COUNTS = [4, 4, 2, 0, 0, 0];

    const IN_PROGRESS_LESSON_DRAFTS = [
        [21 * 60, ['레그 프레스 45°' => '세트 구성 메모 저장']],
        [7 * 60, ['바벨 백 스쿼트' => '3세트까지 기록, 80kg 8회']],
        [30, ['바벨 백 스쿼트' => "척추 중립이 잘 되지 않음,\n골반이 너무 빠짐"]],
    ];

    const SETTLEMENT_LESSON_HOURS = [6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23];

    const KIM_MINSU_AVAILABILITIES = [
        [Weekday::MON, '08:00', '10:00'], [Weekday::MON, '13:00', '16:00'], [Weekday::TUE, '06:00', '11:00'],
        [Weekday::WED, '08:00', '12:00'], [Weekday::WED, '16:00', '20:00'], [Weekday::THU, '08:00', '12:00'],
        [Weekday::FRI, '08:00', '12:00'], [Weekday::SAT, '09:00', '14:00'],
    ];

    const KIM_MINSU_WEEK_LESSONS = [
        [Weekday::MON, '09:00', '지은경'], [Weekday::MON, '13:00', '이승재'], [Weekday::TUE, '17:00', '정인범'], [Weekday::FRI, '15:00', '우돌석'],
    ];

    const LEE_JIWON_AVAILABILITIES = [
        [Weekday::MON, '09:00', '12:00'], [Weekday::MON, '14:00', '18:00'], [Weekday::TUE, '08:00', '13:00'], [Weekday::TUE, '18:00', '21:00'],
        [Weekday::WED, '09:00', '12:00'], [Weekday::WED, '19:00', '22:00'], [Weekday::THU, '07:00', '12:00'], [Weekday::FRI, '09:00', '12:00'],
        [Weekday::FRI, '15:00', '21:00'], [Weekday::SAT, '10:00', '14:00'],
    ];

    const LEE_JIWON_WEEK_LESSONS = [
        [Weekday::MON, '10:00'], [Weekday::MON, '15:00'], [Weekday::WED, '11:00'], [Weekday::THU, '08:00'], [Weekday::FRI, '16:00'],
        [Weekday::TUE, '08:00'], [Weekday::TUE, '09:00'], [Weekday::TUE, '10:00'], [Weekday::TUE, '11:00'], [Weekday::TUE, '12:00'],
        [Weekday::TUE, '18:00'], [Weekday::TUE, '19:00'], [Weekday::TUE, '20:00'],
    ];

    const TRAINER_CAREER_YEARS = ['김민수' => 8, '이지원' => 5, '박민수' => 3, '최서연' => 6, '도현' => 4, '김다은' => 3, '김태성' => 10, '김지원' => 5];

    const TRAINER_REVIEW_COUNTS = ['김민수' => 128, '이지원' => 96, '박민수' => 120, '최서연' => 150, '도현' => 110];

    const KIM_MINSU_REVIEW_SUMMARY = ['total' => 128, 'waiting_count' => 10, 'replied_count' => 118, 'private_count' => 2, 'reply_rate' => 92];

    const KIM_MINSU_KEYWORD_COUNTS = [
        SatisfactionKeyword::POSTURE_CARE => 6,
        SatisfactionKeyword::KIND => 5,
        SatisfactionKeyword::PROFESSIONAL => 4,
        SatisfactionKeyword::FITS_MY_LEVEL => 2,
        SatisfactionKeyword::CLEAR_EXPLANATION => 1,
    ];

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

    const REVIEW_LESSON_HOURS = [18, 17, 16, 15, 14, 13, 12, 11, 10, 9];

    const LEE_JIHOON_TODAY_MESSAGES = [
        [User::class, '14:01', MessageType::TEXT, '오늘 수업 너무 좋았어요! 감사합니다 🙏', '14:05'],
        [Trainer::class, '14:05', MessageType::TEXT, '고생하셨어요 지훈님! 폼 많이 좋아졌어요 💪', '14:08'],
        [Trainer::class, '14:06', MessageType::TEXT, '다음 수업 때 폼롤러 가져올게요!', '14:08'],
        [Trainer::class, '14:10', MessageType::LESSON_ENDED, null, null],
        [Trainer::class, '14:14', MessageType::TEXT, '다음 수업 때 뵙겠습니다!', null],
    ];

    const PARK_SEOYEON_OWNER_MESSAGES = [
        [User::class, '14:14', '안녕하세요! PT 4회권을 12회권으로 업그레이드 가능한가요?', null],
        [Owner::class, '14:21', '안녕하세요 박서연님! 네, 차액만 결제하시면 바로 전환 가능합니다 😊', '14:25'],
        [User::class, '14:25', "오 좋네요.\n차액이 얼마나 될까요?", null],
        [Owner::class, '14:30', '현재 4회권 잔여 2회 기준으로 12회권 전환 시 1,020,000원입니다. 결제 도와드릴까요?', '14:33'],
        [User::class, '14:33', "네 그럼 이번 주말에 방문해서\n결제할게요!", null],
    ];

    const CHOI_SEOYEON_REPLY = '네 그때 뵙겠습니다 😊';
    const JUNG_TAEHO_MESSAGE = '첫 PT였는데 재밌어요. 감사합니다 😊';

    const CONSULTATION_DASHBOARD_ROWS = [
        ['김민지', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.', ConsultationPurpose::PT, ConsultationStatus::PENDING, 1, '11:00'],
        ['이도윤', '혹시 PT 상담은 어떻게 하면 되나요?', ConsultationPurpose::PT, ConsultationStatus::PENDING, 1, '14:00'],
        ['박서연', 'PT 4회권을 12회권으로 업그레이드 가능한가요?', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 2, '15:00'],
        ['정태우', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 2, '17:00'],
        ['최유진', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, 3, '12:00'],
    ];

    const JUNG_TAEWOO_CALENDAR_VISITS = [
        [Weekday::MON, '08:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::MON, '11:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::MON, '14:00', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.'],
        [Weekday::THU, '10:00', '동네 할인 되나요?'],
    ];

    const REJECTED_CONSULTATION_TIME = '16:00';

    const LEE_JIHOON_INQUIRIES = [
        [InquiryType::FACILITY, '3층 러닝머신 5번 소음이 심해요', '벨트 쪽에서 큰 소음이 나요. 점검 부탁드립니다.', 8, '21:10', 0, '안녕하세요 지훈님! 5번 러닝머신은 5/13 오전 점검 완료했습니다. 불편 드려 죄송합니다 🙏', 7, '11:20'],
        [InquiryType::SUGGESTION, '아침 GX 시간대 추가 건의', '오전 7시 스피닝 클래스가 있으면 좋겠어요.', 12, '07:40', 1, null, null, null],
        [InquiryType::HYGIENE, '샤워실 수압 문의', '남자 샤워실 끝자리 수압이 약해요.', 20, '22:15', 0, '배관 점검 후 정상화되었습니다. 알려주셔서 감사합니다!', 18, '14:00'],
    ];

    const INQUIRY_PANEL_ROWS = [
        ['김민지', InquiryType::HYGIENE, '5층 샤워실 온수가 미지근해요', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.'],
        ['이도윤', InquiryType::SUGGESTION, '주말 새벽 6시 오픈 운영을 검토해주세요', '주말 새벽 6시 오픈 운영을 검토해주세요'],
        ['박서연', InquiryType::MEMBERSHIP, 'PT 4회권을 12회권으로 업그레이드 가능한가요?', 'PT 4회권을 12회권으로 업그레이드 가능한가요?'],
        ['정태우', InquiryType::FACILITY, '러닝머신 7번이 매번 멈춰요', '7번 러닝머신이 10분쯤 뛰면 갑자기 속도가 0으로 떨어지면서 멈춰요. 벌써 세 번째예요. 위험할 뻔했습니다. 점검 부탁드립니다.'],
        ['최유진', InquiryType::SUGGESTION, '락커룸 자물쇠가 너무 작아요', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.'],
    ];

    const INQUIRY_PHOTO_USER = '정태우';

    const LEE_JIHOON_PAST_CENTERS = ['바디핏 역삼' => 300, '코어짐 선릉' => 450, 'PT스튜디오 25' => 600];

    const OWNER_BOARD_EMAILS = [
        '박서연' => 'seoyeon@gmail.com', '정태우' => 'taewoo@naver.com', '한지원' => 'jiwon@kakao.com', '임수아' => 'sua@hotmail.com',
        '조현우' => 'hyunwoo@daum.net', '김재현' => 'jaehyun@gmail.com', '노수민' => 'sumin@gmail.com', '유다인' => 'dain@kakao.com',
    ];

    const THIS_MONTH_JOINED_TRAINER = '김지원';

    const LEE_JIHOON_COACHING_MEMO = "• 무릎 인대 약함: 와이드, 풀스쿼트 주의\n• 단백질 1.6g/kg 목표\n• 6월 목표: 백스쿼트 90kg 5회";

    const NOTICE_BOARD_VIEW_COUNTS = [
        '5월 시설 정기점검 안내 (러닝머신 교체)' => 842,
        '여름맞이 PT 10회 등록 시 2회 추가 증정 🎁' => 1530,
        '샤워실 온수 공급 시간 변경 안내' => 421,
        '친구 추천 이벤트: 추천인, 신규회원 모두 1개월 무료' => 0,
        '주차장 만차 시 인근 공영주차장 이용 안내' => 288,
        '4월 출석왕 이벤트 결과 발표' => 967,
        '개인정보 처리방침 개정 안내' => 0,
    ];

    const MAY_HOLIDAY_DESCRIPTION = '<p>안녕하세요, 스트롱핏 강남점입니다.</p>'
        . '<p>5월 5일 어린이날은 정상 휴무입니다. 5월 6일 대체공휴일은 06:00 ~ 18:00 단축 운영하며, GX 수업은 휴강됩니다.</p>'
        . '<p>PT 예약은 트레이너별 일정을 확인 후 진행해 주세요. 이용에 참고 부탁드립니다.</p>';

    const INSERT_CHUNK_SIZE = 500;

    const DASHBOARD_APP_USER_COUNT = 312;
    const DASHBOARD_PREVIOUS_APP_USER_COUNT = 303;
    const DASHBOARD_PT_TICKET_COUNT = 186;
    const DASHBOARD_PREVIOUS_PT_TICKET_COUNT = 165;
    const DASHBOARD_CHECK_IN_COUNT = 161;
    const DASHBOARD_PREVIOUS_CHECK_IN_COUNT = 134;
    const DASHBOARD_PENDING_INQUIRY_CHANGE = -3;

    const OWNER_BOARD_STATUS_COUNTS = [UserStatus::EXPIRING => 18, UserStatus::EXPIRED => 12, UserStatus::DORMANT => 24];

    const APP_USER_NAME_PREFIX = '앱 이용 회원';
    const APP_USER_TRAINERS = ['이서연', '최유리', '정도윤', '박정호'];

    const DASHBOARD_TRAINER_LESSONS = [
        '이서연' => ['10:00', '14:00', '17:00'],
        '박정호' => ['14:00', '17:00', '20:00'],
        '최유리' => ['18:00', '21:00'],
        '정도윤' => ['08:00', '11:00'],
    ];

    const DASHBOARD_CANCELED_LESSON_TIME = '15:00';
    const DASHBOARD_YESTERDAY_LESSON_TIME = '11:00';

    const DASHBOARD_JOURNALS = [
        ['김민수', '박서연', BodyPart::LOWER, 12, '오늘 60kg 8회 4세트. 폼 안정. 다음주 65kg 도전 예정.', ['스쿼트' => [[60, 8], [60, 8], [60, 8], [60, 8]], '레그 프레스 45°' => [[100, 12], [100, 12], [100, 12]]]],
        ['이서연', '정태우', BodyPart::UPPER, 60, '풀업 보조 없이 5회 성공! 어깨 컨디션 양호.', ['등' => [[0, 5], [0, 5], [0, 5]], '랫풀다운' => [[40, 12], [40, 12], [40, 12]]]],
        ['박정호', '임수아', BodyPart::CORE, 120, '플랭크 자세 좋아짐. 손목 통증으로 푸시업 대체 진행.', ['안정성' => [[0, 12], [0, 12], [0, 12]]]],
        ['김민수', '한지원', BodyPart::LOWER, 180, '무릎 부담 줄이는 폼으로 변경. 통증 8에서 3으로 호전.', ['재활' => [[20, 15], [20, 15], [20, 15]], '레그 익스텐션' => [[25, 12], [25, 12]]]],
    ];

    const DASHBOARD_JOURNAL_EXERCISES = ['스쿼트' => BodyPart::LOWER, '등' => BodyPart::BACK, '안정성' => BodyPart::CORE, '재활' => BodyPart::LOWER];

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

    const LEE_SUMIN_UNREAD_MESSAGES = [
        ['20:00', '오늘 수업 끝나고 식단 질문 드려도 될까요?'],
        ['20:02', '저녁에 탄수화물을 얼마나 먹어야 할지 궁금해요.'],
    ];

    private array $centers = [];

    private array $trainers = [];

    private array $centerUsers = [];

    private array $ptProducts = [];

    private array $routines = [];

    private array $notices = [];

    private ?Conversation $kimMinsuConversation = null;

    private ?LessonJournal $leeJihoonArrivedJournal = null;

    private ?Carbon $leeJihoonJournalArrivedAt = null;

    private int $contactSequence = 0;

    private array $appUserIds = [];

    private array $laterAppUserIds = [];

    private int $appUserTicketCount = 0;

    private array $appUserTrainerIds = [];

    private array $reviewSatisfactions = [];

    public function run(): void
    {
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

        foreach (self::GANGNAM_FACILITIES as $index => $facility) {
            CenterFacility::factory()->create(['center_id' => $this->centers['강남점']->id, 'name' => $facility, 'order' => $index + 1]);
        }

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

        $this->centers['짐무드 선릉점'] = $this->createOtherOwnerCenter('짐무드 선릉점', null);

        $this->centers['바디핏 역삼'] = $this->createOtherOwnerCenter('바디핏 역삼', self::NEARBY_CENTER_LONGITUDES['바디핏 역삼']);
        $this->centers['코어짐 선릉'] = $this->createOtherOwnerCenter('코어짐 선릉', self::NEARBY_CENTER_LONGITUDES['코어짐 선릉']);
        $this->centers['PT스튜디오 25'] = $this->createOtherOwnerCenter('PT스튜디오 25', self::NEARBY_CENTER_LONGITUDES['PT스튜디오 25'], 'D5520');

        return $this;
    }

    public function createTrainers()
    {
        $gangnam = $this->centers['강남점'];

        $this->trainers['김민수'] = $this->createTrainer('김민수', Gender::MALE, 'MS941');
        $this->addCenterTrainer('김민수', $gangnam, CenterTrainerStatus::ACTIVE, today()->subYears(2));
        $this->addCenterTrainer('김민수', $this->centers['짐무드 선릉점'], CenterTrainerStatus::ACTIVE, today()->subYear());

        foreach (['박정호' => Gender::MALE, '이지원' => Gender::FEMALE, '김재현' => Gender::MALE] as $name => $gender) {
            $this->trainers[$name] = $this->createTrainer($name, $gender);
            $this->addCenterTrainer($name, $gangnam, CenterTrainerStatus::ACTIVE, today()->subYear());
        }

        $this->trainers['노수민'] = $this->createTrainer('노수민', Gender::FEMALE);
        $this->addCenterTrainer('노수민', $gangnam, CenterTrainerStatus::ON_LEAVE, today()->subYear());

        $this->trainers['조현우'] = $this->createTrainer('조현우', Gender::MALE);
        $this->addCenterTrainer('조현우', $gangnam, CenterTrainerStatus::RESIGNED, today()->subYears(2));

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

        $this->centerUsers['송예진'] = CenterUser::factory()->unlinked()->create([
            'center_id' => $gangnam->id,
            'name' => '송예진',
            'contact' => '01055663344',
            'email' => 'yejin@gmail.com',
            'joined_on' => today()->subDays(5)->toDateString(),
        ]);

        $emptyUser = User::factory()->create(['name' => '한가람', 'contact' => '01000000001', 'center_id' => $gangnam->id]);
        CenterUser::factory()->create(['center_id' => $gangnam->id, 'user_id' => $emptyUser->id]);

        User::factory()->create(['contact' => '01000000002', 'center_id' => null]);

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

        CenterUser::factory()->create([
            'center_id' => $gangnam->id,
            'user_id' => $withdrawnUser->id,
            'joined_on' => $withdrawnSignedUpAt->toDateString(),
            'linked_at' => $withdrawnSignedUpAt,
        ]);

        return $this;
    }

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

        foreach ([[1, 89000, 1], [3, 240000, 1], [6, 450000, 1], [12, 790000, 0]] as [$months, $price, $isVisible]) {
            MembershipProduct::factory()->create([
                'center_id' => $gangnam->id,
                'name' => "정기 {$months}개월",
                'months' => $months,
                'price' => $price,
                'is_visible' => $isVisible,
            ]);
        }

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
        $this->createMembership('이지훈', '헬스장 이용권', 12, 790000, today()->addDays(112)->subMonths(12)->addDay(), today()->addDays(112));

        $this->createMembership('김민지', '정기 1개월', 1, 89000, today()->subDays(26), today()->addDays(4));
        $this->createMembership('최유진', '정기 6개월', 6, 450000, today()->subDays(3), today()->addMonths(6)->subDays(3));
        $this->createMembership('노수민', '정기 3개월', 3, 240000, today()->subMonth(), today()->addMonths(2));
        $this->createMembership('송예진', '정기 1개월', 1, 89000, today()->subDays(5), today()->addMonth()->subDays(5));
        $this->createMembership('이도윤', '정기 3개월', 3, 240000, today()->subMonths(3)->subDays(10), today()->subDays(10));

        foreach (['박민지', '지은경', '이승재', '정인범', '우돌석'] as $name) {
            $this->createMembership($name, '정기 6개월', 6, 450000, today()->subDays(60), today()->addMonths(4));
        }

        return $this;
    }

    public function createPtTickets()
    {
        $today = today();

        $ticket = $this->createPtTicket('이지훈', '김민수', '여름맞이 특가 PT 30회권', 30, 2700000, $today->copy()->subMonths(2), $today->copy()->addMonths(2), 10, TrainerUserSource::CODE);
        $this->setLeeJihoonPastLessonMinutes($ticket);
        $this->createLesson($ticket, 11, $today->copy()->setTime(19, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 12, $today->copy()->addDays(3)->setTime(19, 0), LessonStatus::SCHEDULED);

        $ticket = $this->createPtTicket('박지영', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(60), $today->copy()->addDays(5), 3, TrainerUserSource::CODE);
        $this->createLesson($ticket, 4, $today->copy()->setTime(8, 0), $this->getTodayLessonStatus($today->copy()->setTime(8, 0)));

        $ticket = $this->createPtTicket('이수민', '김민수', 'PT 20회', 20, 1800000, $today->copy()->subMonths(3), $today->copy()->addMonths(3), 11);
        $this->createLesson($ticket, 12, $today->copy()->setTime(10, 0), $this->getTodayLessonStatus($today->copy()->setTime(10, 0)));

        $ticket = $this->createPtTicket('정태호', '김민수', 'PT 15회', 15, 800000, $today->copy()->subDays(2), $today->copy()->addMonths(6), 0, TrainerUserSource::TICKET, $this->ptProducts['PT 15회']);
        $this->createLesson($ticket, 1, $today->copy()->setTime(14, 0), LessonStatus::SCHEDULED);

        $ticket = $this->createPtTicket('김다은', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(50), $today->copy()->addMonths(4), 6);
        $this->createLesson($ticket, 7, $today->copy()->setTime(20, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 7, $today->copy()->setTime(16, 0), LessonStatus::CANCELED);

        $ticket = $this->createPtTicket('최우진', '김민수', 'PT 10회', 10, 900000, $today->copy()->subDays(10), $today->copy()->addMonths(6), 1);
        $this->createLesson($ticket, 2, $today->copy()->setTime(21, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 3, $today->copy()->setTime(22, 0), LessonStatus::SCHEDULED);
        $this->createLesson($ticket, 4, $today->copy()->setTime(23, 0), LessonStatus::SCHEDULED);

        $this->createSeolleungTodayLesson();

        $this->createPtTicket('박서연', '김민수', 'PT 24회', 24, 2160000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 18);
        $this->createPtTicket('한지원', '김민수', 'PT 24회', 24, 2160000, $today->copy()->subMonths(5), $today->copy()->addMonth(), 22);
        $this->createPtTicket('유다인', '박정호', 'PT 24회', 24, 2640000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 15);
        $this->createPtTicket('조현우', '최유리', 'PT 6회', 6, 720000, $today->copy()->subDays(40), $today->copy()->addMonths(2), 4);
        $ticket = $this->createPtTicket('문지호', '정도윤', 'PT 12회', 12, 1380000, $today->copy(), $today->copy()->addMonths(4), 0);
        $this->createLesson($ticket, 1, $today->copy()->setTime(17, 0), LessonStatus::SCHEDULED);
        $this->createPtTicket('정태우', '이서연', 'PT 12회', 12, 1380000, $today->copy()->subMonths(3), $today->copy()->addDays(6), 5);
        $this->createPtTicket('임수아', '박정호', 'PT 12회', 12, 1380000, $today->copy()->subMonths(3), $today->copy()->addDays(7), 3);
        $this->createPtTicket('김재현', '이서연', 'PT 12회', 12, 1380000, $today->copy()->subMonths(4), $today->copy()->addMonths(2), 12);
        $this->createPtTicket('서나래', '김민수', 'PT 10회', 10, 900000, $today->copy()->subMonths(7), $today->copy()->subMonth(), 8);

        return $this;
    }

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

    private function getFreeTodayAt(int $trainerId, string $time): Carbon
    {
        $startedAt = today()->setTimeFromTimeString($time);

        if (self::overlapsAny($startedAt, 60, Availability::getBusyRanges($trainerId, $startedAt, $startedAt->copy()->addHour()))) {
            throw new RuntimeException("트레이너 {$trainerId} 의 오늘 {$time} 에 다른 수업이 있습니다.");
        }

        return $startedAt;
    }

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

    public function createPayments()
    {
        $rows = [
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

            if ($userName === '정태우') {
                $refundedAt = $paidAt->copy()->setTime(17, 0)->format('Y-m-d H:i:s');
                $payment->update(['status' => PaymentStatus::REFUNDED, 'refunded_at' => $refundedAt, 'refund_amount' => $price]);
                $ticket->update(['refunded_at' => $refundedAt]);
            }
        }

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

    public function createSettlement()
    {
        $gangnam = $this->centers['강남점'];
        $kimMinsu = $this->trainers['김민수'];
        $monthStart = today()->startOfMonth();
        $paymentLimit = $this->getPaymentBoardLastRowAt();
        $canPayThisMonth = $monthStart->lt($paymentLimit);

        $slot = 0;
        $getSettlementPaidAt = function (Carbon $wantedAt) use ($monthStart, $paymentLimit, $canPayThisMonth, &$slot): Carbon {
            $slot++;
            $paidAt = $wantedAt->copy()->min($paymentLimit->copy()->subMinutes($slot))->copy();

            return $canPayThisMonth ? $paidAt->max($monthStart->copy()->addMinutes($slot))->copy() : $paidAt;
        };

        foreach ([8, 11, 13] as $daysAgo) {
            $paidAt = $getSettlementPaidAt(today()->subDays($daysAgo)->setTime(15, 0));
            $ticket = $this->createSinglePtTicket('이지훈', '김민수', '1회 PT권', 90000, $paidAt, $this->ptProducts['1회 PT권']);
            $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, 0);
        }

        $userNames = ['박민지', '지은경', '이승재', '정인범', '우돌석'];
        $thirtyTickets = collect($userNames)->map(function (string $userName, int $index) use ($monthStart, $getSettlementPaidAt) {
            $paidAt = $getSettlementPaidAt($monthStart->copy()->setTime(5, 0)->addMinutes($index * 10));
            $ticket = $this->createPtTicket($userName, '김민수', 'PT 30회', 30, 2700000, $paidAt, $paidAt->copy()->addMonths(6), 0);
            $this->createPtPayment($ticket, $paidAt, PaymentMethod::CARD, 0);

            return $ticket;
        });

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

        $this->createLesson($thirtyTickets[0], $rounds[0] + 1, today()->subDay()->setTime(18, 0), LessonStatus::CANCELED);

        return $this;
    }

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

    public function createAvailabilities()
    {
        $gangnam = $this->centers['강남점'];
        $monday = Weekday::getMonday(today());
        $weeklyEndedOn = $monday->copy()->addDays(49);

        foreach (self::KIM_MINSU_AVAILABILITIES as [$day, $startTime, $endTime]) {
            $this->createAvailability('김민수', $gangnam, $day, $startTime, $endTime, AvailabilityRepeat::WEEKLY, Weekday::getDateInWeek($day, today()), $weeklyEndedOn);
        }

        $thursday = Weekday::getDateInWeek(Weekday::THU, today());
        $this->createAvailability('김민수', $gangnam, Weekday::THU, '17:00', '21:00', AvailabilityRepeat::THIS_WEEK, $thursday, $thursday);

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

    public function createPtBookings()
    {
        $gangnam = $this->centers['강남점'];
        $leeJihoon = $this->centerUsers['이지훈'];
        $kimMinsu = $this->trainers['김민수'];
        $today = today();

        $requestedAt = $today->copy()->addDays(2)->setTime(19, 0);
        $requestedRange = [$requestedAt->format('Y-m-d H:i:s'), $requestedAt->copy()->addHour()->format('Y-m-d H:i:s')];

        $summerTicket = $leeJihoon->ptTickets()->where('name', '여름맞이 특가 PT 30회권')->firstOrFail();
        $this->createPtBooking($leeJihoon, '김민수', $this->findFreeSlot($kimMinsu, $gangnam, $leeJihoon, [$requestedRange]), [
            'pt_ticket_id' => $summerTicket->id,
            'product_name' => $summerTicket->name,
            'created_at' => now()->subMinutes(90)->max($today),
        ]);

        $this->createPtBooking($leeJihoon, '김민수', $requestedAt, [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => 'PT 1회권',
            'purposes' => [PtPurpose::DIET, PtPurpose::EXERCISE_LEARNING],
            'description' => '오늘 무릎이 조금 아파요. 하체 강도 조절 부탁드립니다.',
            'created_at' => now()->subMinute()->max($today),
        ]);

        $this->createPtBooking($leeJihoon, '김민수', $requestedAt, [
            'pt_product_id' => $this->ptProducts['1회 PT권']->id,
            'product_name' => 'PT 1회권',
            'status' => PtBookingStatus::REJECTED,
            'created_at' => now()->subHours(3)->max($today),
            'responded_at' => now()->subHours(2)->max($today),
        ]);

        $this->createAcceptedTrialBooking($leeJihoon, Weekday::getDateInWeek(Weekday::THU, today())->setTime(11, 0));

        $consultedAt = Weekday::getMonday(today())->subDays(2)->setTime(10, 0);
        $this->createPtBooking($leeJihoon, '박서연', $consultedAt, [
            'pt_product_id' => $this->ptProducts['PT 상담']->id,
            'product_name' => 'PT 상담',
            'status' => PtBookingStatus::REJECTED,
            'created_at' => $consultedAt->copy()->subDays(3),
            'responded_at' => $consultedAt->copy()->subDays(2),
        ]);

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

    public function createConsultations()
    {
        $today = today();
        $rejectReason = '해당 시간에는 상담할 수 있는 직원이 없어요. 다른 시간으로 다시 신청해 주세요.';

        $lastWeekVisitedAt = $today->copy()->subWeek()->setTime(13, 0);
        $this->createConsultation('김민지', '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.', ConsultationPurpose::PT, ConsultationStatus::ACCEPTED, $lastWeekVisitedAt, $lastWeekVisitedAt->copy()->subDay());

        $this->createConsultation('최유진', '락커룸 자물쇠가 너무 작아요. 큰 사이즈도 비치해주세요.', ConsultationPurpose::PT, ConsultationStatus::REJECTED, $today->copy()->addDay()->setTimeFromTimeString(self::REJECTED_CONSULTATION_TIME), now()->subDays(2), $rejectReason);

        foreach (array_reverse(self::JUNG_TAEWOO_CALENDAR_VISITS, true) as $index => [$day, $time, $description]) {
            $visitedAt = Weekday::getDateInWeek($day, $today)->setTimeFromTimeString($time);
            $createdAt = now()->subDay()->subMinutes(30 + $index * 10)->min($visitedAt->copy()->subDay());

            $this->createConsultation('정태우', $description, ConsultationPurpose::MEMBERSHIP, ConsultationStatus::ACCEPTED, $visitedAt, $createdAt);
        }

        $this->createConsultation('정태우', '러닝머신 7번이 매번 멈춰요. 점검 부탁드립니다.', ConsultationPurpose::PT, ConsultationStatus::REJECTED, $today->copy()->addDay()->setTime(9, 0), now()->subDay()->subMinutes(20), $rejectReason);

        $createdAts = self::getConsultationDashboardCreatedAts();

        foreach (array_reverse(self::CONSULTATION_DASHBOARD_ROWS, true) as $index => [$userName, $description, $purpose, $status, $visitDays, $time]) {
            $this->createConsultation($userName, $description, $purpose, $status, $today->copy()->addDays($visitDays)->setTimeFromTimeString($time), $createdAts[$index]);
        }

        $this->createYeoksamConsultations();

        return $this;
    }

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

        foreach (['김민수' => 1, '이지원' => 2, '박민수' => 3, '최서연' => 4] as $name => $photoNumber) {
            $this->attachImage($this->trainers[$name], 'img', "images/user-trainers/trainer_photo_{$photoNumber}.png");
        }

        $kimMinsuProfile = $this->trainers['김민수']->trainerProfile;
        foreach (range(1, 5) as $photoNumber) {
            $this->attachImage($kimMinsuProfile, 'photo_imgs', 'images/user-trainer-profile/trainer_photo.png');
        }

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

        $namedQuery = fn () => CenterUser::query()->where('center_id', $gangnam->id)->whereNotIn('id', [...$this->appUserIds, ...$this->laterAppUserIds]);
        $statusCounts = collect(self::OWNER_BOARD_STATUS_COUNTS)->map(fn (int $count, string $status) => max(0, $count - $namedQuery()->whereUserStatus($status)->count()))->all();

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

    public function createReviews()
    {
        $screenRepliedCount = $this->createKimMinsuScreenReviewsOnExistingLessons();
        $existingLessonReviewCount = Review::query()->count();

        $lessonCounts = [...self::TRAINER_REVIEW_COUNTS, '김민수' => self::TRAINER_REVIEW_COUNTS['김민수'] - $existingLessonReviewCount];
        $reviewLessons = $this->createReviewLessons($lessonCounts);
        $lessonsOf = fn (string $trainerName) => $reviewLessons->where('trainer_id', $this->trainers[$trainerName]->id)->values();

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

    public function createConversations()
    {
        $gangnam = $this->centers['강남점'];
        $owner = Owner::query()->findOrFail($gangnam->owner_id);
        $kimMinsu = $this->trainers['김민수'];
        $leeJihoon = User::query()->findOrFail($this->centerUsers['이지훈']->user_id);
        $senders = [User::class => $leeJihoon, Trainer::class => $kimMinsu];

        $rows = [];

        $kimMinsuConversation = $this->kimMinsuConversation;

        $repliedReview = Review::query()->with('lesson')->where('center_user_id', $this->centerUsers['이지훈']->id)->where('content', self::LEE_JIHOON_REPLIED_REVIEW)->firstOrFail();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::LESSON_ENDED, null, $repliedReview->lesson_id, Carbon::parse($repliedReview->lesson->ended_at), $repliedReview->created_at, null];

        $journalReadAt = $this->leeJihoonJournalArrivedAt->copy()->addHour();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::JOURNAL_ARRIVED, null, $this->leeJihoonArrivedJournal->lesson_id, $this->leeJihoonJournalArrivedAt, $journalReadAt, null];

        $yesterday = today()->subDay();
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::PHOTO, null, null, $yesterday->copy()->setTime(20, 0), $yesterday->copy()->setTime(20, 30), 'images/user-trainer-profile/trainer_photo.png'];
        $rows[] = [$kimMinsuConversation, $kimMinsu, MessageType::FILE, null, null, $yesterday->copy()->setTime(20, 1), $yesterday->copy()->setTime(20, 30), 'images/user-trainers/trainer_photo_1.png'];

        foreach (self::LEE_JIHOON_TODAY_MESSAGES as [$senderClass, $sentTime, $type, $body, $readTime]) {
            $sentAt = self::getTodayMessageAt($sentTime, '14:14');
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

        $leeSuminConversation = $this->createConversation($gangnam, ConversationType::USER_TRAINER, $this->centerUsers['이수민'], $kimMinsu);
        $leeSumin = User::query()->findOrFail($this->centerUsers['이수민']->user_id);
        foreach (self::LEE_SUMIN_UNREAD_MESSAGES as [$sentTime, $body]) {
            $rows[] = [$leeSuminConversation, $leeSumin, MessageType::TEXT, $body, null, today()->subDays(2)->setTimeFromTimeString($sentTime), null, null];
        }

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

        foreach ([$kimMinsuConversation, $choiSeoyeonConversation, $jungTaehoConversation, $leeSuminConversation, $seolleungConversation, $ownerConversation] as $conversation) {
            $openedAt = $conversation->messages()->min('created_at');
            $conversation->update(['created_at' => $openedAt, 'updated_at' => $openedAt]);
        }

        Block::factory()->create(['user_id' => $this->centerUsers['박지영']->user_id, 'trainer_id' => $kimMinsu->id, 'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)]);
        Block::factory()->create(['user_id' => $this->centerUsers['박지영']->user_id, 'trainer_id' => $this->trainers['장인범']->id, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)]);

        return $this;
    }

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

    public function createCheckIns()
    {
        $recentRows = [3 => ['19:42', '21:08'], 5 => ['10:10', '11:30'], 7 => ['20:00', '21:15']];

        foreach (range(1, 7) as $daysAgo) {
            [$checkedInTime, $checkedOutTime] = $recentRows[$daysAgo] ?? ['19:42', '21:08'];
            $day = today()->subDays($daysAgo);

            $this->createCheckIn('이지훈', $day->copy()->setTimeFromTimeString($checkedInTime), $day->copy()->setTimeFromTimeString($checkedOutTime));
        }

        foreach (array_diff(self::getLeeJihoonCheckInDaysAgo(), range(1, 7)) as $daysAgo) {
            $day = today()->subDays($daysAgo);

            $this->createCheckIn('이지훈', $day->copy()->setTime(18, 40), $day->copy()->setTime(20, 20));
        }

        $this->createCheckIn('박지영', $this->todayAtOrNow(7, 50), null);

        foreach (range(1, 20) as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(19, 0);
            $this->createCheckIn('정태우', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        $this->createCheckIn('유다인', $this->todayAtOrNow(13, 0), null);
        foreach (range(1, 39) as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(13, 0);
            $this->createCheckIn('유다인', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        foreach ([15, 18, 21] as $daysAgo) {
            $checkedInAt = today()->subDays($daysAgo)->setTime(19, 0);
            $this->createCheckIn('조현우', $checkedInAt, $checkedInAt->copy()->addMinutes(90));
        }

        return $this;
    }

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

    public function createNotices()
    {
        $gangnam = $this->centers['강남점'];
        $today = today();
        $bothAppAudiences = [NoticeAudience::ALL, NoticeAudience::TRAINER];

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

        $this->createNotice($gangnam, [
            'type' => NoticeType::EVENT,
            'title' => '5월 가정의 달, PT 패키지 최대 20% 할인!',
            'description' => '<p>5월 가정의 달을 맞아 PT 패키지를 최대 20% 할인합니다.</p>',
            'published_at' => $today->copy()->subDays(24)->setTime(9, 0),
            'ended_on' => $today->copy()->addDays(11),
            'is_banner' => 1,
            'audiences' => $bothAppAudiences,
        ]);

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

    public function createNotifications()
    {
        $leeJihoon = User::query()->findOrFail($this->centerUsers['이지훈']->user_id);
        $kimMinsu = $this->trainers['김민수'];

        $todayLesson = Lesson::query()
            ->where('center_user_id', $this->centerUsers['이지훈']->id)
            ->where('trainer_id', $kimMinsu->id)
            ->scheduledOn(today()->toDateString())
            ->sole();

        $yesterdayAt = today()->subDay()->setTime(13, 58);

        $journalMissingLesson = Lesson::query()
            ->where('trainer_id', $kimMinsu->id)
            ->where('status', LessonStatus::COMPLETED)
            ->where('ended_at', '<=', $yesterdayAt->copy()->subDay())
            ->whereDoesntHave('journal', fn ($journalQuery) => $journalQuery->whereNotNull('written_at'))
            ->latest('ended_at')
            ->firstOrFail();

        $this->leeJihoonArrivedJournal = LessonJournal::query()
            ->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->where('center_user_id', $this->centerUsers['이지훈']->id))
            ->where('written_at', '<=', $yesterdayAt->format('Y-m-d H:i:s'))
            ->latest('written_at')
            ->firstOrFail();
        $this->leeJihoonJournalArrivedAt = $yesterdayAt->copy();
        $this->kimMinsuConversation = $this->createConversation($this->centers['강남점'], ConversationType::USER_TRAINER, $this->centerUsers['이지훈'], $kimMinsu);

        $reminderMessage = '오늘 ' . Carbon::parse($todayLesson->scheduled_started_at)->format('H:i') . ' PT 30분 전이에요.';

        $mayHoliday = $this->notices['5월 휴무 안내 (어린이날)'];
        $aprilHoliday = $this->notices['4월 휴무 안내'];
        $marchHoliday = $this->notices['3월 휴무 안내'];

        $rows = [
            [$leeJihoon, NotificationType::LESSON_REMINDER, '김민수 트레이너', $reminderMessage, $todayLesson, now()->subMinutes(10), false],
            [$leeJihoon, NotificationType::NOTICE_PUBLISHED, '5월 휴무 안내 (어린이날)', '새 공지가 등록됐어요', $mayHoliday, now()->subHour(), false],
            [$leeJihoon, NotificationType::JOURNAL_WRITTEN, '수업일지가 도착했어요', '김민수 트레이너가 수업일지를 보냈어요.', $this->kimMinsuConversation, $yesterdayAt, true],
            [$leeJihoon, NotificationType::NOTICE_PUBLISHED, '4월 휴무 안내', '새 공지가 등록됐어요', $aprilHoliday, Carbon::parse($aprilHoliday->pushed_at), true],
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

        NotificationSetting::factory()->for($this->centerUsers['박지영']->user, 'account')->create(['type' => NotificationSettingType::NEWS, 'is_enabled' => 0]);
        NotificationSetting::factory()->for($this->centerUsers['김민지']->user, 'account')->create(['type' => NotificationSettingType::PUSH, 'is_enabled' => 0]);

        return $this;
    }

    public function createRoutines()
    {
        $exercises = Exercise::query()->get()->keyBy('name');
        $routineExercisesOf = fn (array $exerciseNames) => collect($exerciseNames)
            ->map(fn (string $exerciseName) => [$exercises[$exerciseName], self::ROUTINE_SETS, $exerciseName === '바벨 백 스쿼트' ? self::SQUAT_SETTINGS : []])
            ->all();

        TrainerUser::factory()->byCode()->create([
            'trainer_id' => $this->trainers['박정호']->id,
            'center_user_id' => $this->centerUsers['이지훈']->id,
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
        ]);

        $tuesdayExercises = $routineExercisesOf(self::TUESDAY_LOWER_EXERCISES);
        $tuesdayExercises[4][1][0] = [RoutineSetType::WARMUP, 0, 12];

        $this->routines['화요일 하체 데이'] = $this->createRoutine('김민수', ['title' => '화요일 하체 데이', 'difficulty' => RoutineDifficulty::BEGINNER], $tuesdayExercises, now()->subDays(14));

        foreach ([RoutineDifficulty::NOVICE => 10, RoutineDifficulty::INTERMEDIATE => 9, RoutineDifficulty::ADVANCED => 8] as $difficulty => $daysAgo) {
            $this->routines["하체 집중 루틴 {$difficulty}"] = $this->createRoutine('김민수', ['title' => '하체 집중 루틴', 'difficulty' => $difficulty], $routineExercisesOf(self::FOCUSED_LOWER_EXERCISES), now()->subDays($daysAgo));
        }

        $this->createRoutine('박정호', ['title' => '하체 집중 루틴', 'difficulty' => RoutineDifficulty::INTERMEDIATE], $routineExercisesOf(self::FOCUSED_LOWER_EXERCISES), now()->subDays(7));

        $this->createRoutine('김민수', ['title' => '하체 집중 루틴', 'body_part' => null, 'difficulty' => null, 'target_minutes' => null, 'is_draft' => 1], [
            [$exercises['바벨 백 스쿼트'], array_fill(0, 4, [RoutineSetType::MAIN, 60, 10]), []],
            [$exercises['레그 컬'], array_fill(0, 3, [RoutineSetType::MAIN, 40, 15]), []],
        ], now()->subDay());

        $this->createRoutine('김민수', ['title' => '상체 집중 루틴', 'body_part' => BodyPart::UPPER, 'difficulty' => RoutineDifficulty::BEGINNER], [], now()->subDays(20));

        return $this;
    }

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
            $writtenAt = $endedAt->copy()->addSeconds(min(20 * 60, intdiv((int) $endedAt->diffInSeconds(now()), 2)));
            $records = $this->getRoutineRecords($parkJiyoungRoutine, [], ['벤치프레스' => '바를 내릴 때 팔꿈치가 너무 벌어지지 않게 45도를 유지해 주세요.']);

            $this->createLessonJournal($parkJiyoungLesson, $parkJiyoungRoutine, $records, '상체 루틴을 잘 따라오셨어요. 다음 수업에는 벤치프레스 무게를 5kg 올려볼게요.', $writtenAt);
        }

        $leeSuminRoutine = $this->createUserRoutine('이수민', '다이어트 전신 루틴', BodyPart::FULL_BODY, ['바벨 백 스쿼트', '랫풀다운', '벤치프레스'], [[RoutineSetType::WARMUP, 40, 15], [RoutineSetType::MAIN, 50, 12], [RoutineSetType::MAIN, 50, 12]], now()->subDays(14));
        $leeSuminLesson = $todayLessonOf('이수민');

        if ($leeSuminLesson->status === LessonStatus::COMPLETED) {
            $this->createLessonJournal($leeSuminLesson, $leeSuminRoutine, $this->getRoutineRecords($leeSuminRoutine), null, null);
        }

        $this->startLeeJihoonTodayLesson($todayLessonOf('이지훈'), $focusedRoutine);

        return $this;
    }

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
        $seolleungTicket->lessons()->update(['round' => 2]);
        $seolleungLesson = $this->createLesson($seolleungTicket, 1, $startedAt, LessonStatus::COMPLETED);
        $records = ['바벨 백 스쿼트' => [null, [[40, 12], [50, 10], [50, 10]]]];
        $routine = $this->createDeletedRoutine('하체 기본 루틴', BodyPart::LOWER, $records, $startedAt, '김민수', $seolleungUser);
        $this->createLessonJournal($seolleungLesson, $routine, $records, '선릉점 첫 수업이에요. 하체 기본 자세를 익혔어요.', now()->subMinutes(5));

        return $this;
    }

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

    private function createLessonJournal(Lesson $lesson, Routine $routine, array $records, ?string $review, ?Carbon $writtenAt): LessonJournal
    {
        $startedAt = Carbon::parse($lesson->started_at);
        $recordedUntil = $lesson->ended_at === null ? now() : Carbon::parse($lesson->ended_at);
        $exercises = Exercise::withTrashed()->get()->keyBy('name');
        $routineExercises = $routine->routineExercises()->with(['exercise', 'routineSets' => fn ($routineSetQuery) => $routineSetQuery->ordered()])->ordered()->get();
        $setCount = collect($records)->sum(fn (array $record) => count($record[1]));
        $setNumber = 0;

        $journal = LessonJournal::factory()->create([
            'lesson_id' => $lesson->id,
            'routine_id' => $routine->id,
            'body_part' => $routine->body_part,
            'review' => $review,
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

    private function getFreeStartAtOrBefore(int $trainerId, Carbon $wantedAt, int $minutes): Carbon
    {
        $startedAt = $wantedAt->copy();

        while (self::overlapsAny($startedAt, $minutes, Availability::getBusyRanges($trainerId, $startedAt, $startedAt->copy()->addMinutes($minutes)))) {
            $startedAt->subHour();
        }

        return $startedAt;
    }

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

        $lastCompletedOn = $expiredOn->copy()->startOfDay()->min(Weekday::getMonday(today())->subDay())->copy();

        for ($round = 1; $round <= $completedCount; $round++) {
            $wantedAt = $lastCompletedOn->copy()->subDays(($completedCount - $round) * 3)->setTime(19, 0);
            $this->createLesson($ticket, $round, $this->getFreeStartAtOrBefore($trainer->id, $wantedAt, 60), LessonStatus::COMPLETED);
        }

        return $ticket;
    }

    private function createSinglePtTicket(string $userName, string $trainerName, string $name, int $price, Carbon $startedAt, ?PtProduct $ptProduct = null, ?Carbon $boughtAt = null): PtTicket
    {
        return $this->createPtTicket($userName, $trainerName, $name, 1, $price, $startedAt->copy(), $startedAt->copy()->addMonths(12), 0, TrainerUserSource::TICKET, $ptProduct, $boughtAt ?? $startedAt->copy());
    }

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

    private function createUsedSinglePtPayment(string $userName, string $trainerName, int $price, Carbon $paidAt, string $method, int $installmentMonths = 0): void
    {
        $lessonStartedAt = $this->getFreeStartAtOrBefore($this->trainers[$trainerName]->id, $paidAt->copy()->subHours(2)->startOfHour(), 60);
        $ticket = $this->createSinglePtTicket($userName, $trainerName, '1회 PT', $price, $lessonStartedAt, null, $paidAt);

        $this->createPtPayment($ticket, $paidAt, $method, $installmentMonths);
        $this->createLesson($ticket, 1, $lessonStartedAt, LessonStatus::COMPLETED);
    }

    private function getPaymentBoardLastRowAt(): Carbon
    {
        return today()->subDays(3)->setTime(10, 0);
    }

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

    private static function spreadOverDays(int $count, Carbon $firstDay, Carbon $lastDay): array
    {
        $days = collect(CarbonPeriod::create($firstDay->copy()->startOfDay(), $lastDay->copy()->startOfDay()))->map(fn (Carbon $day) => $day->toDateString());
        $dailyCount = intdiv($count, $days->count());
        $remainder = $count % $days->count();

        return $days->mapWithKeys(fn (string $day, int $index) => [$day => $dailyCount + ($index < $remainder ? 1 : 0)])->all();
    }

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
