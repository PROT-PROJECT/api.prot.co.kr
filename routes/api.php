<?php

use App\Http\Controllers\ClientErrorController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware("admin")->prefix("/admin")->group(function () {
    Route::get("/admins/me", [\App\Http\Controllers\Api\AdminController::class, "show"]);
    Route::get("/two-factor", [\App\Http\Controllers\Api\Admin\TwoFactorController::class, "show"]);
    Route::post("/two-factor", [\App\Http\Controllers\Api\Admin\TwoFactorController::class, "store"]);
    Route::post("/two-factor/confirm", [\App\Http\Controllers\Api\Admin\TwoFactorController::class, "confirm"]);
    Route::get("/centers", [\App\Http\Controllers\Api\Admin\CenterController::class, "index"]);

    Route::middleware("admin-role:SUPER,SETTLEMENT")->group(function () {
        Route::resource("/payments", \App\Http\Controllers\Api\Admin\PaymentController::class)->only(["index", "show"]);
        Route::resource("/subscription-payments", \App\Http\Controllers\Api\Admin\SubscriptionPaymentController::class)->only(["index", "show"]);
        Route::patch("/subscription-payments/{subscriptionPayment}/refund", [\App\Http\Controllers\Api\Admin\SubscriptionPaymentController::class, "refund"]);
    });

    Route::middleware("admin-role:SUPER")->group(function () {
        Route::delete("/admins", [\App\Http\Controllers\Api\Admin\AdminController::class, "destroy"]);
        Route::resource("/admins", \App\Http\Controllers\Api\Admin\AdminController::class)->only(["index", "store", "show", "update"]);
        Route::get("/access-logs", [\App\Http\Controllers\Api\Admin\AdminAccessLogController::class, "index"]);
        Route::patch("/inquiries/{inquiry}/assignee", [\App\Http\Controllers\Api\Admin\InquiryController::class, "assign"]);
        Route::patch("/conversations/{conversation}/assignee", [\App\Http\Controllers\Api\Admin\ConversationController::class, "assign"]);
    });

    Route::middleware("admin-role:SUPER,GENERAL")->group(function () {
        Route::get("/hq-notices", [\App\Http\Controllers\Api\HqNoticeController::class, "index"]);
        Route::post("/hq-notices", [\App\Http\Controllers\Api\HqNoticeController::class, "store"]);
        Route::delete("/hq-notices/{hqNotice}", [\App\Http\Controllers\Api\HqNoticeController::class, "destroy"]);
        Route::patch("/sequence", [\App\Http\Controllers\Api\Admin\AdminUtilController::class, "sequence"]);
        Route::patch("/order", [\App\Http\Controllers\Api\Admin\AdminUtilController::class, "order"]);
        Route::patch("/update", [\App\Http\Controllers\Api\Admin\AdminUtilController::class, "update"]);

        Route::get("/users", [\App\Http\Controllers\Api\Admin\UserController::class, "index"]);
        Route::get("/users/{user}", [\App\Http\Controllers\Api\Admin\UserController::class, "show"])->withTrashed();
        Route::patch("/users/{user}", [\App\Http\Controllers\Api\Admin\UserController::class, "update"]);
        Route::patch("/users/{user}/suspension", [\App\Http\Controllers\Api\Admin\UserController::class, "updateSuspension"])->withTrashed();
        Route::delete("/users", [\App\Http\Controllers\Api\Admin\UserController::class, "destroy"]);

        Route::get("/trainers", [\App\Http\Controllers\Api\Admin\TrainerController::class, "index"]);
        Route::get("/trainers/{trainer}", [\App\Http\Controllers\Api\Admin\TrainerController::class, "show"])->withTrashed();
        Route::patch("/trainers/{trainer}", [\App\Http\Controllers\Api\Admin\TrainerController::class, "update"]);
        Route::patch("/trainers/{trainer}/suspension", [\App\Http\Controllers\Api\Admin\TrainerController::class, "updateSuspension"])->withTrashed();
        Route::delete("/trainers", [\App\Http\Controllers\Api\Admin\TrainerController::class, "destroy"]);

        Route::get("/owners", [\App\Http\Controllers\Api\Admin\OwnerController::class, "index"]);
        Route::get("/owners/{owner}", [\App\Http\Controllers\Api\Admin\OwnerController::class, "show"]);
        Route::patch("/owners/{owner}", [\App\Http\Controllers\Api\Admin\OwnerController::class, "update"]);
        Route::delete("/owners", [\App\Http\Controllers\Api\Admin\OwnerController::class, "destroy"]);

        Route::delete("/centers", [\App\Http\Controllers\Api\Admin\CenterController::class, "destroy"]);
        Route::resource("/centers", \App\Http\Controllers\Api\Admin\CenterController::class)->only(["show", "update"]);
        Route::patch("/centers/{center}/subscription/cancel", [\App\Http\Controllers\Api\Admin\CenterController::class, "cancelSubscription"]);
        Route::get("/centers/{center}/contract", [\App\Http\Controllers\Api\Admin\CenterController::class, "contract"]);
        Route::put("/centers/{center}/contract", [\App\Http\Controllers\Api\Admin\CenterController::class, "saveContract"]);
        Route::delete("/centers/{center}/contract", [\App\Http\Controllers\Api\Admin\CenterController::class, "deleteContract"]);
        Route::get("/processing-agreements", [\App\Http\Controllers\Api\Admin\CenterController::class, "pendingProcessingAgreements"]);
        Route::get("/centers/{center}/processing-agreement", [\App\Http\Controllers\Api\Admin\CenterController::class, "processingAgreement"]);
        Route::put("/centers/{center}/processing-agreement", [\App\Http\Controllers\Api\Admin\CenterController::class, "saveProcessingAgreement"]);
        Route::delete("/center-trainers", [\App\Http\Controllers\Api\Admin\CenterTrainerController::class, "destroy"]);
        Route::resource("/center-trainers", \App\Http\Controllers\Api\Admin\CenterTrainerController::class)->only(["index", "show", "update"]);

        Route::get("/center-app-stats", [\App\Http\Controllers\Api\Admin\CenterAppStatController::class, "index"]);
        Route::get("/center-app-stats/summary", [\App\Http\Controllers\Api\Admin\CenterAppStatController::class, "summary"]);

        Route::delete("/check-ins", [\App\Http\Controllers\Api\Admin\CheckInController::class, "destroy"]);
        Route::resource("/check-ins", \App\Http\Controllers\Api\Admin\CheckInController::class)->only(["index", "show", "update"]);
        Route::delete("/membership-products", [\App\Http\Controllers\Api\Admin\MembershipProductController::class, "destroy"]);
        Route::resource("/membership-products", \App\Http\Controllers\Api\Admin\MembershipProductController::class)->only(["index", "show", "update"]);

        Route::delete("/center-users", [\App\Http\Controllers\Api\Admin\CenterUserController::class, "destroy"]);
        Route::resource("/center-users", \App\Http\Controllers\Api\Admin\CenterUserController::class)->only(["index", "show", "update"])->withTrashed(["show"]);
        Route::delete("/memberships", [\App\Http\Controllers\Api\Admin\MembershipController::class, "destroy"]);
        Route::resource("/memberships", \App\Http\Controllers\Api\Admin\MembershipController::class)->only(["index", "show", "update"]);
        Route::delete("/pt-tickets", [\App\Http\Controllers\Api\Admin\PtTicketController::class, "destroy"]);
        Route::resource("/pt-tickets", \App\Http\Controllers\Api\Admin\PtTicketController::class)->only(["index", "show", "update"]);

        Route::delete("/pt-products", [\App\Http\Controllers\Api\Admin\PtProductController::class, "destroy"]);
        Route::resource("/pt-products", \App\Http\Controllers\Api\Admin\PtProductController::class)->only(["index", "show", "update"]);

        Route::delete("/exercises", [\App\Http\Controllers\Api\Admin\ExerciseController::class, "destroy"]);
        Route::resource("/exercises", \App\Http\Controllers\Api\Admin\ExerciseController::class)->only(["index", "store", "show", "update"]);
        Route::delete("/routines", [\App\Http\Controllers\Api\Admin\RoutineController::class, "destroy"]);
        Route::resource("/routines", \App\Http\Controllers\Api\Admin\RoutineController::class)->only(["index", "show", "update"]);

        Route::delete("/pt-bookings", [\App\Http\Controllers\Api\Admin\PtBookingController::class, "destroy"]);
        Route::resource("/pt-bookings", \App\Http\Controllers\Api\Admin\PtBookingController::class)->only(["index", "show", "update"]);

        Route::delete("/consultations", [\App\Http\Controllers\Api\Admin\ConsultationController::class, "destroy"]);
        Route::resource("/consultations", \App\Http\Controllers\Api\Admin\ConsultationController::class)->only(["index", "show", "update"]);

        Route::resource("/trainer-profiles", \App\Http\Controllers\Api\Admin\TrainerProfileController::class)->only(["index", "show", "update"]);
        Route::delete("/trainer-certificates", [\App\Http\Controllers\Api\Admin\TrainerCertificateController::class, "destroy"]);
        Route::resource("/trainer-certificates", \App\Http\Controllers\Api\Admin\TrainerCertificateController::class)->only(["index", "show", "update"]);
        Route::delete("/reviews", [\App\Http\Controllers\Api\Admin\ReviewController::class, "destroy"]);
        Route::resource("/reviews", \App\Http\Controllers\Api\Admin\ReviewController::class)->only(["index", "show", "update"]);

        Route::resource("/conversations", \App\Http\Controllers\Api\Admin\ConversationController::class)->only(["index", "show"]);
        Route::post("/conversations/{conversation}/original", [\App\Http\Controllers\Api\Admin\ConversationController::class, "original"]);
        Route::patch("/conversations/{conversation}/reports/handle", [\App\Http\Controllers\Api\Admin\ConversationController::class, "handleReports"]);

        Route::delete("/notices", [\App\Http\Controllers\Api\Admin\NoticeController::class, "destroy"]);
        Route::resource("/notices", \App\Http\Controllers\Api\Admin\NoticeController::class)->only(["index", "show", "update"]);

        Route::delete("/inquiries", [\App\Http\Controllers\Api\Admin\InquiryController::class, "destroy"]);
        Route::resource("/inquiries", \App\Http\Controllers\Api\Admin\InquiryController::class)->only(["index", "show", "update"]);
        Route::post("/inquiries/{inquiry}/original", [\App\Http\Controllers\Api\Admin\InquiryController::class, "original"]);

        Route::resource("/lessons", \App\Http\Controllers\Api\Admin\LessonController::class)->only(["index", "show", "update"]);
    });
});

// 누구나 (회원 센터 선택, 길찾기, 트레이너 헬스장 추가 검색, 센터 자세히보기 시트)
Route::get("/centers", [\App\Http\Controllers\Api\CenterController::class, "index"]);
Route::get("/centers/{center}", [\App\Http\Controllers\Api\CenterController::class, "show"]);

// 로그인, 가입은 IP 당 요청 횟수를 전체 한도보다 낮게 제한한다 (RouteServiceProvider 의 auth 한도)
Route::middleware('throttle:auth')->group(function () {
    // 관리자 로그인 (이메일과 비밀번호, admin 가드)
    Route::post("/admin/login", [\App\Http\Controllers\Api\AdminController::class, "login"]);
Route::post("/admin/password-reset/code", [\App\Http\Controllers\Api\AdminPasswordResetController::class, "store"])->middleware('throttle:admin-password-code');
Route::post("/admin/password-reset", [\App\Http\Controllers\Api\AdminPasswordResetController::class, "update"])->middleware('throttle:admin-password-reset');

    // 회원 (휴대폰 인증)
    Route::post("/sign-up", [\App\Http\Controllers\Api\AuthController::class, "signUp"]);
    Route::post("/sign-in", [\App\Http\Controllers\Api\AuthController::class, "signIn"]);
    Route::post("/sign-in/restore", [\App\Http\Controllers\Api\AuthController::class, "restore"]);

    // 트레이너 (휴대폰 인증, trainer 가드). 트레이너 미들웨어 묶음(trainer) 밖에 같은 앞부분으로 둔다
    Route::prefix("/trainer")->group(function () {
        Route::post("/sign-up", [\App\Http\Controllers\Api\Trainer\AuthController::class, "signUp"]);
        Route::post("/sign-in", [\App\Http\Controllers\Api\Trainer\AuthController::class, "signIn"]);
        Route::post("/sign-in/restore", [\App\Http\Controllers\Api\Trainer\AuthController::class, "restore"]);
    });

    // 대표 (헬스장 코드와 비밀번호, 대표자 휴대폰 인증, owner 가드). 대표 미들웨어 묶음(owner) 밖에 같은 앞부분으로 둔다
    Route::prefix("/owner")->group(function () {
        Route::post("/business-numbers/verify", [\App\Http\Controllers\Api\Owner\AuthController::class, "verifyBusinessNumber"]);
        Route::post("/sign-up", [\App\Http\Controllers\Api\Owner\AuthController::class, "signUp"]);
        Route::post("/sign-in", [\App\Http\Controllers\Api\Owner\AuthController::class, "signIn"]);
        Route::post("/password-reset", [\App\Http\Controllers\Api\Owner\AuthController::class, "resetPassword"]);
    });
});

// 연락처 인증번호 발송/확인 (회원앱)
Route::post("/contact-verifications", [\App\Http\Controllers\Api\ContactVerificationController::class, "store"]);
Route::post("/contact-verifications/verify", [\App\Http\Controllers\Api\ContactVerificationController::class, "verify"])->middleware('throttle:verify');
Route::post("/trainer/contact-verifications", [\App\Http\Controllers\Api\Trainer\ContactVerificationController::class, "store"]);
Route::post("/trainer/contact-verifications/verify", [\App\Http\Controllers\Api\Trainer\ContactVerificationController::class, "verify"])->middleware('throttle:verify');
Route::post("/owner/contact-verifications", [\App\Http\Controllers\Api\Owner\ContactVerificationController::class, "store"]);
Route::post("/owner/contact-verifications/verify", [\App\Http\Controllers\Api\Owner\ContactVerificationController::class, "verify"])->middleware('throttle:verify');

Route::middleware(['user', 'record-app-usage'])->group(function () {
    Route::post("/logout", [\App\Http\Controllers\Api\AuthController::class, "logout"]);
    // 채팅 실시간 채널 인증 (정해야할것 12-B, routes/channels.php). 트레이너 /api/trainer, 대표 /api/owner 에도 같은 주소가 있다
    Route::post("/broadcasting/auth", [\Illuminate\Broadcasting\BroadcastController::class, "authenticate"]);
    // 토큰 재발급. 회원앱이 앱을 열 때 부른다 (정해야할것 01-D)
    Route::post("/renew-token", [\App\Http\Controllers\Api\AuthController::class, "renewToken"]);
    Route::get("/users/me", [\App\Http\Controllers\Api\UserController::class, "show"]);
    Route::get("/consent-records", [\App\Http\Controllers\Api\ConsentRecordController::class, "index"]);
    Route::delete("/users", [\App\Http\Controllers\Api\UserController::class, "destroy"]);
    Route::patch("/users/me", [\App\Http\Controllers\Api\UserController::class, "update"]);
    // 위치기반서비스 이용약관 동의. 트레이너 /api/trainer 에도 같은 모양의 주소가 있다
    Route::post("/users/me/location-agreement", [\App\Http\Controllers\Api\UserController::class, "agreeLocation"]);
    Route::delete("/users/me/location-agreement", [\App\Http\Controllers\Api\UserController::class, "withdrawLocation"]);
    Route::get("/mypage", [\App\Http\Controllers\Api\MypageController::class, "show"]);
    // 회원 성장: 출석으로 쌓는 경험치와 칭호 (홈 출석과 칭호 요약, 나의 성장, 칭호 보관함, 마이)
    Route::get("/growth", [\App\Http\Controllers\Api\GrowthController::class, "show"]);
    Route::patch("/growth/representative-title", [\App\Http\Controllers\Api\GrowthController::class, "updateRepresentativeTitle"]);
    Route::get("/points", [\App\Http\Controllers\Api\PointController::class, "show"]);
    Route::get("/points/histories", [\App\Http\Controllers\Api\PointController::class, "histories"]);
    Route::get("/coupons", [\App\Http\Controllers\Api\CouponController::class, "index"]);
    Route::post("/coupons/{coupon}/exchange", [\App\Http\Controllers\Api\CouponController::class, "exchange"])->withTrashed();
    Route::get("/user-coupons", [\App\Http\Controllers\Api\UserCouponController::class, "index"]);
    Route::get("/user-coupons/for-payment", [\App\Http\Controllers\Api\UserCouponController::class, "forPayment"]);
    Route::post("/center-users", [\App\Http\Controllers\Api\CenterUserController::class, "store"]);

    // 체크인 화면과 입장. 입장은 회원앱이 센터 비콘을 감지하거나 웹에서 체크인 QR 을 찍을 때 부른다. 퇴장은 운동을 끝낼 때(/workouts 의 record, end, sets) 남고, 끝내지 않은 출석은 입장 6시간 뒤 check-ins:close-open 명령이 남긴다
    Route::get("/check-ins", [\App\Http\Controllers\Api\CheckInController::class, "index"]);
    Route::get("/check-ins/reward", [\App\Http\Controllers\Api\CheckInController::class, "reward"]);
    Route::post("/check-ins", [\App\Http\Controllers\Api\CheckInController::class, "store"]);

    Route::get("/membership-pauses", [\App\Http\Controllers\Api\MembershipPauseController::class, "index"]);
    Route::get("/membership-pauses/preview", [\App\Http\Controllers\Api\MembershipPauseController::class, "preview"]);
    Route::post("/membership-pauses", [\App\Http\Controllers\Api\MembershipPauseController::class, "store"]);
    Route::post("/membership-pauses/{membershipPause}/release", [\App\Http\Controllers\Api\MembershipPauseController::class, "release"]);
    Route::get("/memberships/current", [\App\Http\Controllers\Api\MembershipController::class, "current"]);
    Route::get("/pt-tickets/current", [\App\Http\Controllers\Api\PtTicketController::class, "current"]);
    Route::get("/cancel-rule-changes", [\App\Http\Controllers\Api\CancelRuleChangeController::class, "index"]);
    Route::patch("/pt-tickets/{ptTicket}/cancel-rule-change", [\App\Http\Controllers\Api\CancelRuleChangeController::class, "update"]);

    // 루틴확인과 루틴 진행. 세트 완료마다 기록하고 마지막 세트에서 운동이 끝난다
    Route::get("/routines", [\App\Http\Controllers\Api\RoutineController::class, "index"]);
    Route::post("/workouts", [\App\Http\Controllers\Api\WorkoutController::class, "store"]);
    // 홈 운동 카드 뱃지의 오늘 운동 상태. /workouts/{workout} 보다 앞에 둬야 today 가 운동 id 로 잡히지 않는다
    Route::get("/workouts/today", [\App\Http\Controllers\Api\WorkoutController::class, "today"]);
    Route::get("/health-consents", [\App\Http\Controllers\Api\PtHealthConsentController::class, "index"]);
    Route::patch("/pt-tickets/{ptTicket}/health-consent", [\App\Http\Controllers\Api\PtHealthConsentController::class, "update"]);
    Route::get("/workouts/{workout}", [\App\Http\Controllers\Api\WorkoutController::class, "show"]);
    Route::post("/workouts/{workout}/sets", [\App\Http\Controllers\Api\WorkoutSetController::class, "store"]);
    Route::post("/workouts/{workout}/pause", [\App\Http\Controllers\Api\WorkoutController::class, "pause"]);
    Route::post("/workouts/{workout}/resume", [\App\Http\Controllers\Api\WorkoutController::class, "resume"]);
    Route::post("/workouts/{workout}/end", [\App\Http\Controllers\Api\WorkoutController::class, "end"]);
    Route::post("/workouts/{workout}/record", [\App\Http\Controllers\Api\WorkoutController::class, "record"]);

    // 마이피티 다가오는 일정, 지난 수업과 수업일지확인 (08)
    Route::get("/lessons", [\App\Http\Controllers\Api\LessonController::class, "index"]);
    Route::get("/lessons/{lesson}", [\App\Http\Controllers\Api\LessonController::class, "show"]);
    Route::get("/lesson-confirmations", [\App\Http\Controllers\Api\LessonConfirmationController::class, "index"]);
    Route::patch("/lessons/{lesson}/confirmation", [\App\Http\Controllers\Api\LessonConfirmationController::class, "update"]);
    Route::get("/lessons/{lesson}/link-preview", [\App\Http\Controllers\Api\LessonLinkPreviewController::class, "show"])->middleware('throttle:link-preview');
    // 수업 만족도 응답 (대화의 수업 종료, 수업일지 도착 카드의 [만족도 응답])
    Route::get("/lessons/{lesson}/satisfaction", [\App\Http\Controllers\Api\LessonSatisfactionController::class, "show"]);
    Route::patch("/lessons/{lesson}/satisfaction", [\App\Http\Controllers\Api\LessonSatisfactionController::class, "update"]);

    Route::post("/trainer-users", [\App\Http\Controllers\Api\TrainerUserController::class, "store"])->middleware('throttle:join-code');
    Route::get("/trainers", [\App\Http\Controllers\Api\TrainerController::class, "index"]);
    Route::get("/trainers/{trainer}", [\App\Http\Controllers\Api\TrainerController::class, "show"]);
    Route::get("/trainers/{trainer}/reviews", [\App\Http\Controllers\Api\ReviewController::class, "index"]);

    // PT 예약. 트레이너 시간표, 예약 옵션, 예약 일정 시간 칸은 06 회원 트레이너 상세(/trainers/{trainer})와 같은 앞부분이라 06 라우트와 같은 회원 묶음에 둔다
    Route::get("/trainers/{trainer}/availabilities", [\App\Http\Controllers\Api\AvailabilityController::class, "index"]);
    Route::get("/trainers/{trainer}/availabilities/slots", [\App\Http\Controllers\Api\AvailabilityController::class, "slots"]);
    Route::get("/trainers/{trainer}/booking-options", [\App\Http\Controllers\Api\PtBookingController::class, "options"]);
    Route::get("/pt-bookings", [\App\Http\Controllers\Api\PtBookingController::class, "index"]);
    Route::post("/pt-bookings", [\App\Http\Controllers\Api\PtBookingController::class, "store"]);
    // 결제 상품 신청: 결제 주문(토스페이먼츠 결제창 전)과 결제 승인(결제창 successUrl 뒤)이 신청을 만든다 (사용자 지시 11-30)
    Route::post("/pt-bookings/orders", [\App\Http\Controllers\Api\PtBookingController::class, "storeOrder"]);
    Route::post("/pt-bookings/orders/confirm", [\App\Http\Controllers\Api\PtBookingController::class, "confirmOrder"]);
    Route::patch("/pt-bookings/{ptBooking}/cancel", [\App\Http\Controllers\Api\PtBookingController::class, "cancel"]);
    // 신청 한 건(예약 변경 화면), 예약 변경 (신청 24시간 안 한 번)과 그 시간 칸
    Route::get("/pt-bookings/{ptBooking}", [\App\Http\Controllers\Api\PtBookingController::class, "show"]);
    Route::get("/pt-bookings/{ptBooking}/slots", [\App\Http\Controllers\Api\PtBookingController::class, "slots"]);
    Route::patch("/pt-bookings/{ptBooking}/reschedule", [\App\Http\Controllers\Api\PtBookingController::class, "reschedule"]);

    // 상담신청의 날짜 칸과 시간 버튼(시간 새로고침도 다시 부른다), 문의하기 (05)
    Route::get("/consultations/available-times", [\App\Http\Controllers\Api\ConsultationController::class, "availableTimes"]);
    Route::post("/consultations", [\App\Http\Controllers\Api\ConsultationController::class, "store"]);
    Route::get("/consultations", [\App\Http\Controllers\Api\ConsultationController::class, "index"]);
    Route::get("/consultations/{consultation}", [\App\Http\Controllers\Api\ConsultationController::class, "show"]);

    // 메시지 대화 목록과 대화 (트레이너 프로필의 메시지가 대화를 연다), 채팅 설정의 차단 (12)
    // 홈 메시지 아이콘의 점(읽지 않은 대화 수)은 /conversations/{conversation} 에 잡히지 않게 앞에 둔다
    Route::get("/conversations", [\App\Http\Controllers\Api\ConversationController::class, "index"]);
    Route::get("/conversations/unread-count", [\App\Http\Controllers\Api\ConversationController::class, "unreadCount"]);
    Route::post("/conversations", [\App\Http\Controllers\Api\ConversationController::class, "store"]);
    Route::get("/conversations/{conversation}", [\App\Http\Controllers\Api\ConversationController::class, "show"]);
    Route::patch("/conversations/{conversation}/read", [\App\Http\Controllers\Api\ConversationController::class, "read"]);
    Route::get("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\MessageController::class, "index"]);
    Route::post("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\MessageController::class, "store"])->middleware('throttle:message');
    Route::post("/conversations/{conversation}/reports", [\App\Http\Controllers\Api\ConversationController::class, "report"]);
    Route::delete("/reviews/{review}", [\App\Http\Controllers\Api\ReviewController::class, "destroy"]);
    Route::post("/reviews/{review}/reports", [\App\Http\Controllers\Api\ReviewController::class, "report"]);
    Route::get("/blocks", [\App\Http\Controllers\Api\BlockController::class, "index"]);
    Route::post("/blocks", [\App\Http\Controllers\Api\BlockController::class, "store"]);
    Route::delete("/blocks/{block}", [\App\Http\Controllers\Api\BlockController::class, "destroy"]);

    // 소식(전체, 공지사항, 이벤트 탭과 배너)과 게시글 (13). 03 회원 홈 공지 2행도 목록을 부른다.
    // 조회수는 상세와 따로 게시글 화면이 열렸을 때 올리고 IP 당 횟수를 제한한다 (RouteServiceProvider 의 view 한도)
    Route::get("/notices", [\App\Http\Controllers\Api\NoticeController::class, "index"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\NoticeController::class, "show"]);
    Route::post("/notices/{notice}/view", [\App\Http\Controllers\Api\NoticeController::class, "view"])->middleware('throttle:view');

    // 문의/건의(헬스장 카드와 헬스장변경 시트, 접수하기)와 문의내역 (14). 다른 묶음이 /inquiries/{inquiry} 같은 경로를 더해도 centers, summary 가 먼저 잡히게 앞에 둔다
    Route::get("/inquiries/centers", [\App\Http\Controllers\Api\InquiryController::class, "centers"]);
    Route::get("/inquiries/summary", [\App\Http\Controllers\Api\InquiryController::class, "summary"]);
    Route::get("/inquiries", [\App\Http\Controllers\Api\InquiryController::class, "index"]);
    Route::post("/inquiries", [\App\Http\Controllers\Api\InquiryController::class, "store"]);

    Route::get("/notifications", [\App\Http\Controllers\Api\NotificationController::class, "index"]);
    Route::get("/notifications/summary", [\App\Http\Controllers\Api\NotificationController::class, "summary"]);
    Route::patch("/notifications/read-all", [\App\Http\Controllers\Api\NotificationController::class, "readAll"]);
    Route::patch("/notifications/{notification}/read", [\App\Http\Controllers\Api\NotificationController::class, "read"]);
    Route::get("/notification-settings", [\App\Http\Controllers\Api\NotificationSettingController::class, "index"]);
    Route::get("/marketing-centers", [\App\Http\Controllers\Api\MarketingCenterController::class, "index"]);
    Route::patch("/marketing-centers/{center}", [\App\Http\Controllers\Api\MarketingCenterController::class, "update"]);
    Route::patch("/notification-settings", [\App\Http\Controllers\Api\NotificationSettingController::class, "update"]);
    // 기기 토큰 지우기는 로그아웃(POST /api/logout) 직전에 부른다
    Route::post("/push-tokens", [\App\Http\Controllers\Api\PushTokenController::class, "store"]);
    Route::delete("/push-tokens", [\App\Http\Controllers\Api\PushTokenController::class, "destroy"]);
});

// 트레이너 (trainer 가드. 트레이너 토큰이 아니면 401, TrainerMiddleware)
Route::middleware('trainer')->prefix("/trainer")->group(function () {
    Route::post("/logout", [\App\Http\Controllers\Api\Trainer\AuthController::class, "logout"]);
    // 채팅 실시간 채널 인증 (정해야할것 12-B, routes/channels.php)
    Route::post("/broadcasting/auth", [\Illuminate\Broadcasting\BroadcastController::class, "authenticate"]);
    // 토큰 재발급. 트레이너앱이 앱을 열 때 부른다 (정해야할것 01-D)
    Route::post("/renew-token", [\App\Http\Controllers\Api\Trainer\AuthController::class, "renewToken"]);
    Route::get("/trainers/me", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "show"]);
    Route::get("/consent-records", [\App\Http\Controllers\Api\ConsentRecordController::class, "index"]);
    Route::post("/trainers/me/location-agreement", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "agreeLocation"]);
    Route::delete("/trainers/me/location-agreement", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "withdrawLocation"]);
    Route::delete("/trainers", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "destroy"]);

    // 홈 요약 카드 가운데 다른 묶음 API 에 없는 문의 카드 값 (03). 오늘 PT, 승인 대기, 이번달은 아래 수업, 예약 신청, 이번달 PT 현황 API 를 쓴다
    Route::get("/home", [\App\Http\Controllers\Api\Trainer\HomeController::class, "index"]);

    Route::get("/center-trainers", [\App\Http\Controllers\Api\Trainer\CenterTrainerController::class, "index"]);
    Route::get("/center-users/{centerUser}/health-records", [\App\Http\Controllers\Api\Trainer\PtHealthRecordController::class, "index"]);
    Route::put("/pt-tickets/{ptTicket}/health-record", [\App\Http\Controllers\Api\Trainer\PtHealthRecordController::class, "update"]);
    Route::post("/center-trainers", [\App\Http\Controllers\Api\Trainer\CenterTrainerController::class, "store"])->middleware('throttle:join-code');
    Route::delete("/center-trainers/{centerTrainer}", [\App\Http\Controllers\Api\Trainer\CenterTrainerController::class, "destroy"]);
    Route::patch("/centers/{center}/select", [\App\Http\Controllers\Api\Trainer\CenterController::class, "select"]);
    Route::post("/centers/{center}/withdraw-consent", [\App\Http\Controllers\Api\Trainer\CenterTrainerController::class, "withdrawConsent"])->whereNumber("center");

    Route::get("/notifications", [\App\Http\Controllers\Api\Trainer\NotificationController::class, "index"]);
    Route::get("/notifications/summary", [\App\Http\Controllers\Api\Trainer\NotificationController::class, "summary"]);
    Route::patch("/notifications/read-all", [\App\Http\Controllers\Api\Trainer\NotificationController::class, "readAll"]);
    Route::patch("/notifications/{notification}/read", [\App\Http\Controllers\Api\Trainer\NotificationController::class, "read"]);
    Route::get("/notification-settings", [\App\Http\Controllers\Api\Trainer\NotificationSettingController::class, "index"]);
    Route::get("/marketing-centers", [\App\Http\Controllers\Api\MarketingCenterController::class, "index"]);
    Route::patch("/marketing-centers/{center}", [\App\Http\Controllers\Api\MarketingCenterController::class, "update"]);
    Route::patch("/notification-settings", [\App\Http\Controllers\Api\Trainer\NotificationSettingController::class, "update"]);
    Route::post("/push-tokens", [\App\Http\Controllers\Api\Trainer\PushTokenController::class, "store"]);
    Route::delete("/push-tokens", [\App\Http\Controllers\Api\Trainer\PushTokenController::class, "destroy"]);

    // PT 상품관리
    Route::get("/pt-products", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "index"]);
    Route::post("/pt-products", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "store"]);
    Route::patch("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "update"]);
    Route::patch("/pt-products/{ptProduct}/visibility", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "visibility"]);
    Route::delete("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "destroy"]);

    // 이번달 PT 현황 (요약 카드는 트레이너 홈 이번달 요약 카드도 쓴다)
    Route::get("/settlement", [\App\Http\Controllers\Api\Trainer\SettlementController::class, "index"]);
    Route::get("/payments", [\App\Http\Controllers\Api\Trainer\PaymentController::class, "index"]);

    // 회원 목록, 회원 상세와 코칭 메모 (11). 회원 상세의 PT 내역은 아래 수업 목록을 center_user_id, status COMPLETED 로 부른다 (08)
    Route::get("/users", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "index"]);
    Route::get("/users/{centerUser}", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "show"]);
    Route::patch("/users/{centerUser}/coaching-memo", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "updateCoachingMemo"]);
    Route::get("/users/{centerUser}/direct-lesson", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "options"]);
    Route::post("/users/{centerUser}/direct-lesson", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "store"]);
    Route::delete("/lessons/{lesson}/direct", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "destroy"]);

    // 회원 루틴과 회원 일지 작성 (수업 루틴 선택도 같은 목록을 쓴다). 운동추가 목록은 지금 센터의 보유 기구이고,
    // 기구 라이브러리는 전체 운동에 보유 여부를 붙이며 고른 운동을 보유 기구에 더한다 (정해야할것 09-A)
    Route::get("/routines", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "index"]);
    Route::post("/routines", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "store"]);
    Route::get("/routines/{routine}", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "show"]);
    Route::patch("/routines/{routine}", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "update"]);
    Route::get("/exercises", [\App\Http\Controllers\Api\Trainer\ExerciseController::class, "index"]);
    Route::get("/library-exercises", [\App\Http\Controllers\Api\Trainer\LibraryExerciseController::class, "index"]);
    Route::post("/center-exercises", [\App\Http\Controllers\Api\Trainer\CenterExerciseController::class, "store"]);

    // 전체 일정, 회원별 PT 내역, 수업 상세(수업 진행 중, 일지 작성, 수정, 확인)와 수업 시작, 메모, 세트 완료, 종료, 일지 작성완료, 임시저장 (08)
    Route::get("/lessons", [\App\Http\Controllers\Api\Trainer\LessonController::class, "index"]);
    Route::get("/lessons/{lesson}", [\App\Http\Controllers\Api\Trainer\LessonController::class, "show"]);
    Route::patch("/lessons/{lesson}/start", [\App\Http\Controllers\Api\Trainer\LessonController::class, "start"]);
    Route::patch("/lessons/{lesson}/memo", [\App\Http\Controllers\Api\Trainer\LessonController::class, "memo"]);
    Route::post("/lessons/{lesson}/pause", [\App\Http\Controllers\Api\Trainer\LessonController::class, "pause"]);
    Route::post("/lessons/{lesson}/resume", [\App\Http\Controllers\Api\Trainer\LessonController::class, "resume"]);
    Route::patch("/lessons/{lesson}/end", [\App\Http\Controllers\Api\Trainer\LessonController::class, "end"]);
    Route::post("/lessons/{lesson}/sets", [\App\Http\Controllers\Api\Trainer\LessonJournalSetController::class, "store"]);
    Route::patch("/lessons/{lesson}/journal", [\App\Http\Controllers\Api\Trainer\LessonJournalController::class, "update"]);
    Route::post("/lessons/{lesson}/journal/send", [\App\Http\Controllers\Api\Trainer\LessonJournalController::class, "send"]);
    // 지난 수업 일지 작성의 운동 추가 (운동추가, 세트 설정 화면을 그대로 쓴다)
    Route::post("/lessons/{lesson}/journal/exercises", [\App\Http\Controllers\Api\Trainer\LessonJournalExerciseController::class, "store"]);
    Route::get("/lessons/{lesson}/journal-drafts", [\App\Http\Controllers\Api\Trainer\LessonJournalDraftController::class, "index"]);
    Route::post("/lessons/{lesson}/journal-drafts", [\App\Http\Controllers\Api\Trainer\LessonJournalDraftController::class, "store"]);
    // 수업일지 외부 링크의 미리보기 (추가 PT 일지 링크 시트). 서버가 외부 주소를 읽어서 계정마다 횟수를 둔다
    Route::get("/link-previews", [\App\Http\Controllers\Api\Trainer\LinkPreviewController::class, "show"])->middleware('throttle:link-preview');

    // 지난 수업 기록: 예약 시간이 끝나도록 시작하지 않은 수업과 일지를 저장하지 않은 수업 목록, 진행 확인 (08, Figma 수정본)
    Route::get("/lesson-records", [\App\Http\Controllers\Api\Trainer\LessonRecordController::class, "index"]);
    Route::patch("/lesson-records/{lesson}/confirm", [\App\Http\Controllers\Api\Trainer\LessonRecordController::class, "confirm"]);
    Route::get("/lesson-confirmations", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "index"]);
    Route::patch("/lessons/{lesson}/no-show", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "noShow"]);
    Route::patch("/lessons/{lesson}/late-cancel", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "lateCancel"]);
    Route::patch("/lessons/{lesson}/restore", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "restore"]);

    // 일정 (주간 일정, 가능시간 등록 시트)과 PT 예약 신청 목록, 요청 상세의 수락, 반려
    Route::get("/availabilities", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "index"]);
    Route::post("/availabilities", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "store"]);
    Route::patch("/availabilities/{availability}", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "update"]);
    Route::delete("/availabilities/{availability}", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "destroy"]);
    Route::get("/pt-bookings", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "index"]);
    Route::get("/pt-bookings/{ptBooking}", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "show"]);
    Route::patch("/pt-bookings/{ptBooking}/accept", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "accept"]);
    Route::patch("/pt-bookings/{ptBooking}/reject", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "reject"]);

    // 내 프로필과 프로필편집 (소속센터 시트는 위 근무 센터 목록과 지금 센터 바꾸기를 쓴다)
    Route::get("/profile", [\App\Http\Controllers\Api\Trainer\TrainerProfileController::class, "show"]);
    Route::patch("/profile", [\App\Http\Controllers\Api\Trainer\TrainerProfileController::class, "update"]);
    // 예약 변경·취소 설정 (마이). 지금 값은 내 프로필의 trainer_profile 이다
    Route::patch("/booking-policy", [\App\Http\Controllers\Api\Trainer\BookingPolicyController::class, "update"]);

    // 회원 만족도 (마이의 "만족 N명", "신규 N", 회원 만족도 화면). 화면을 열면 check 로 신규를 비운다
    Route::get("/satisfaction", [\App\Http\Controllers\Api\Trainer\SatisfactionController::class, "show"]);
    Route::patch("/satisfaction/check", [\App\Http\Controllers\Api\Trainer\SatisfactionController::class, "check"]);

    // 리뷰 관리와 내 프로필 최근 리뷰. summary 가 {review} 경로보다 먼저 잡히게 앞에 둔다
    Route::get("/reviews/summary", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "summary"]);
    Route::get("/reviews", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "index"]);
    Route::patch("/reviews/{review}/reply", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "reply"]);
    Route::delete("/reviews/{review}/reply", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "deleteReply"]);
    Route::patch("/reviews/{review}/private", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "updatePrivate"]);
    Route::post("/reviews/{review}/reports", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "report"]);

    // 헬스장 소식과 게시글 (13). 조회수는 회원과 같이 게시글 화면이 열렸을 때 따로 올린다
    Route::get("/notices", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "index"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "show"]);
    Route::post("/notices/{notice}/view", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "view"])->middleware('throttle:view');

    // 메시지 회원 대화 목록과 대화 상세 (회원 상세, 요청 상세 시트의 메시지가 대화를 연다)
    Route::get("/conversations", [\App\Http\Controllers\Api\Trainer\ConversationController::class, "index"]);
    Route::post("/conversations", [\App\Http\Controllers\Api\Trainer\ConversationController::class, "store"]);
    Route::get("/conversations/{conversation}", [\App\Http\Controllers\Api\Trainer\ConversationController::class, "show"]);
    Route::patch("/conversations/{conversation}/read", [\App\Http\Controllers\Api\Trainer\ConversationController::class, "read"]);
    Route::get("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Trainer\MessageController::class, "index"]);
    Route::post("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Trainer\MessageController::class, "store"])->middleware('throttle:message');
    Route::post("/conversations/{conversation}/reports", [\App\Http\Controllers\Api\Trainer\ConversationController::class, "report"]);
    Route::get("/blocks", [\App\Http\Controllers\Api\Trainer\BlockController::class, "index"]);
    Route::post("/blocks", [\App\Http\Controllers\Api\Trainer\BlockController::class, "store"]);
    Route::delete("/blocks/{trainerBlock}", [\App\Http\Controllers\Api\Trainer\BlockController::class, "destroy"]);
});

// 대표 (owner 가드. 대표 토큰이 아니면 401, OwnerMiddleware). 이용요금을 결제하지 않은 지점에서는 바로 아래 묶음의 API 만 쓸 수 있다 (UsableCenterMiddleware)
Route::middleware(['owner', 'usable-center'])->prefix("/owner")->group(function () {
    // 이용할 수 없는 지점에서도 쓰는 API. 대표 웹이 요금 결제 화면을 그리고 지점을 바꾸는 데 쓴다 (고객 답 12-14)
    Route::withoutMiddleware('usable-center')->group(function () {
        Route::post("/logout", [\App\Http\Controllers\Api\Owner\AuthController::class, "logout"]);
        // 채팅 실시간 채널 인증 (정해야할것 12-B, routes/channels.php)
        Route::post("/broadcasting/auth", [\Illuminate\Broadcasting\BroadcastController::class, "authenticate"]);
        Route::get("/owners/me", [\App\Http\Controllers\Api\Owner\OwnerController::class, "show"]);

        Route::get("/centers", [\App\Http\Controllers\Api\Owner\CenterController::class, "index"]);
        Route::post("/centers", [\App\Http\Controllers\Api\Owner\CenterController::class, "store"]);
        Route::patch("/centers/{center}/select", [\App\Http\Controllers\Api\Owner\CenterController::class, "select"]);
        Route::get("/center", [\App\Http\Controllers\Api\Owner\CenterController::class, "show"]);

        Route::get("/hq-notices", [\App\Http\Controllers\Api\HqNoticeController::class, "index"]);
        Route::get("/notifications", [\App\Http\Controllers\Api\Owner\NotificationController::class, "index"]);
        Route::get("/notifications/summary", [\App\Http\Controllers\Api\Owner\NotificationController::class, "summary"]);
        Route::patch("/notifications/read-all", [\App\Http\Controllers\Api\Owner\NotificationController::class, "readAll"]);
        Route::patch("/notifications/{notification}/read", [\App\Http\Controllers\Api\Owner\NotificationController::class, "read"]);

        Route::get("/subscription", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "show"]);
        Route::post("/subscription/card", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "registerCard"]);
        Route::post("/subscription/pay", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "pay"]);
        Route::post("/subscription/cancel", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "cancel"]);
        Route::delete("/subscription/cancel", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "undoCancel"]);
        Route::get("/subscription/payments", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "payments"]);
        Route::get("/subscription/contract", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "contract"]);
        Route::post("/subscription/contract/agreement", [\App\Http\Controllers\Api\Owner\SubscriptionController::class, "agreeContract"]);
    });

    // 대시보드 KPI 카드와 트레이너 일일 PT 시간표, 방금 작성된 수업 일지 카드 (03). 문의 카드는 아래 문의, 상담 카드는 상담 신청 API 를 쓴다
    Route::get("/dashboard", [\App\Http\Controllers\Api\Owner\DashboardController::class, "index"]);
    Route::get("/dashboard/trainer-timetable", [\App\Http\Controllers\Api\Owner\DashboardController::class, "trainerTimetable"]);
    Route::get("/dashboard/lesson-journals", [\App\Http\Controllers\Api\Owner\DashboardController::class, "lessonJournals"]);
    Route::get("/lesson-confirmations", [\App\Http\Controllers\Api\Owner\LessonConfirmationController::class, "index"]);
    Route::patch("/lessons/{lesson}/confirmation", [\App\Http\Controllers\Api\Owner\LessonConfirmationController::class, "update"]);

    Route::patch("/center", [\App\Http\Controllers\Api\Owner\CenterController::class, "update"]);
    Route::patch("/center/check-in-code", [\App\Http\Controllers\Api\Owner\CenterController::class, "reissueCheckInCode"]);
    Route::post("/center/trainer-invite", [\App\Http\Controllers\Api\Owner\CenterController::class, "renewTrainerInvite"]);
    Route::post("/center/trainer-invite-code", [\App\Http\Controllers\Api\Owner\CenterController::class, "issueTrainerInviteCode"]);
    Route::get("/center/app-stats", [\App\Http\Controllers\Api\Owner\CenterAppStatController::class, "show"]);
    Route::patch("/center/toss-key", [\App\Http\Controllers\Api\Owner\TossKeyController::class, "update"]);
    Route::delete("/center/toss-key", [\App\Http\Controllers\Api\Owner\TossKeyController::class, "destroy"]);
    // 지금 센터의 체크인 비콘 등록, 해제 (설정 체크인 비콘 카드, 사용자 지시 12-11). 관리자도 센터 수정에서 넣는다
    Route::patch("/center/beacon", [\App\Http\Controllers\Api\Owner\BeaconController::class, "update"]);
    Route::delete("/center/beacon", [\App\Http\Controllers\Api\Owner\BeaconController::class, "destroy"]);
    Route::patch("/center/booking-cancel-policy", [\App\Http\Controllers\Api\Owner\BookingCancelPolicyController::class, "update"]);
    Route::patch("/center/point", [\App\Http\Controllers\Api\Owner\PointSettingController::class, "update"]);
    Route::get("/coupons", [\App\Http\Controllers\Api\Owner\CouponController::class, "index"]);
    Route::post("/coupons", [\App\Http\Controllers\Api\Owner\CouponController::class, "store"]);
    Route::patch("/coupons/{coupon}", [\App\Http\Controllers\Api\Owner\CouponController::class, "update"]);
    Route::patch("/coupons/{coupon}/visibility", [\App\Http\Controllers\Api\Owner\CouponController::class, "updateVisibility"]);
    Route::delete("/coupons/{coupon}", [\App\Http\Controllers\Api\Owner\CouponController::class, "destroy"]);
    Route::get("/points", [\App\Http\Controllers\Api\Owner\PointController::class, "index"]);
    Route::get("/points/summary", [\App\Http\Controllers\Api\Owner\PointController::class, "summary"]);
    Route::post("/points/adjustments", [\App\Http\Controllers\Api\Owner\PointController::class, "adjust"]);
    Route::get("/points/center-users/{centerUser}/histories", [\App\Http\Controllers\Api\Owner\PointController::class, "histories"]);
    Route::get("/user-coupons", [\App\Http\Controllers\Api\Owner\UserCouponController::class, "index"]);
    Route::get("/user-coupons/summary", [\App\Http\Controllers\Api\Owner\UserCouponController::class, "summary"]);
    Route::patch("/user-coupons/{userCoupon}/revoke", [\App\Http\Controllers\Api\Owner\UserCouponController::class, "revoke"]);
    Route::get("/center-hours", [\App\Http\Controllers\Api\Owner\CenterHourController::class, "index"]);
    Route::patch("/center-hours", [\App\Http\Controllers\Api\Owner\CenterHourController::class, "update"]);

    // 설정 헬스장 상품의 정기 회원권 카드
    Route::get("/membership-products", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "index"]);
    Route::post("/membership-products", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "store"]);
    Route::patch("/membership-products/{membershipProduct}", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "update"]);
    Route::patch("/membership-products/{membershipProduct}/visibility", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "visibility"]);
    Route::patch("/membership-products/{membershipProduct}/pause-rule", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "pauseRule"]);
    Route::delete("/membership-products/{membershipProduct}", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "destroy"]);

    // 설정 헬스장 상품의 등록된 PT 상품 카드. 대표 모달에 삭제가 없어 삭제 API 를 두지 않는다
    Route::get("/pt-products", [\App\Http\Controllers\Api\Owner\PtProductController::class, "index"]);
    Route::post("/pt-products", [\App\Http\Controllers\Api\Owner\PtProductController::class, "store"]);
    Route::patch("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Owner\PtProductController::class, "update"]);
    Route::patch("/pt-products/{ptProduct}/pause-rule", [\App\Http\Controllers\Api\Owner\PtProductController::class, "pauseRule"]);

    // 설정 보유 기구 탭: 운동 라이브러리 표(지금 센터 보유 여부)와 보유 기구 넣기, 빼기 (정해야할것 09-A)
    Route::get("/exercises", [\App\Http\Controllers\Api\Owner\ExerciseController::class, "index"]);
    Route::post("/center-exercises", [\App\Http\Controllers\Api\Owner\CenterExerciseController::class, "store"]);
    Route::delete("/center-exercises", [\App\Http\Controllers\Api\Owner\CenterExerciseController::class, "destroy"]);

    // 회원 상담 신청 내역 (목록, 분류 탭 건수, 캘린더)과 확인 패널의 수락, 반려. counts, calendar 가 {consultation} 경로보다 먼저 잡히게 앞에 둔다.
    // 상담 시간 설정 모달은 위 center-hours 를 type CONSULTATION 으로 부른다
    Route::get("/consultations/counts", [\App\Http\Controllers\Api\Owner\ConsultationController::class, "counts"]);
    Route::get("/consultations/calendar", [\App\Http\Controllers\Api\Owner\ConsultationController::class, "calendar"]);
    Route::get("/consultations", [\App\Http\Controllers\Api\Owner\ConsultationController::class, "index"]);
    Route::patch("/consultations/{consultation}/accept", [\App\Http\Controllers\Api\Owner\ConsultationController::class, "accept"]);
    Route::patch("/consultations/{consultation}/reject", [\App\Http\Controllers\Api\Owner\ConsultationController::class, "reject"]);

    Route::get("/membership-pauses", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "index"]);
    Route::get("/membership-pauses/preview", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "preview"]);
    Route::get("/membership-pauses/{membershipPause}", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "show"]);
    Route::post("/membership-pauses", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "store"]);
    Route::post("/membership-pauses/{membershipPause}/approve", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "approve"]);
    Route::post("/membership-pauses/{membershipPause}/reject", [\App\Http\Controllers\Api\Owner\MembershipPauseController::class, "reject"]);

    Route::get("/center-users/summary", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "summary"]);
    Route::post("/center-users/link-requests", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "requestLink"]);
    Route::get("/center-users", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "index"]);
    Route::post("/center-users", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "store"]);
    Route::post("/center-users/{centerUser}/pt-sales", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "sellPt"]);
    Route::patch("/center-users/{centerUser}", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "update"]);
    Route::delete("/center-users/{centerUser}", [\App\Http\Controllers\Api\Owner\CenterUserController::class, "destroy"]);

    // 트레이너 관리 (숫자 카드, 트레이너 표, 정보 수정 모달, 삭제)와 회원 리스트, 회원별 정보 패널. summary 가 {centerTrainer} 경로보다 먼저 잡히게 앞에 둔다
    Route::get("/center-trainers/summary", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "summary"]);
    Route::get("/center-trainers", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "index"]);
    Route::get("/center-trainers/satisfaction", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "satisfaction"]);
    Route::get("/center-trainers/{centerTrainer}/satisfaction-responses", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "satisfactionResponses"]);
    Route::get("/center-trainers/{centerTrainer}", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "show"]);
    Route::patch("/center-trainers/{centerTrainer}", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "update"]);
    Route::delete("/center-trainers/{centerTrainer}", [\App\Http\Controllers\Api\Owner\CenterTrainerController::class, "destroy"]);
    Route::get("/center-trainers/{centerTrainer}/users", [\App\Http\Controllers\Api\Owner\TrainerUserController::class, "index"]);
    Route::get("/center-trainers/{centerTrainer}/users/{centerUser}", [\App\Http\Controllers\Api\Owner\TrainerUserController::class, "show"]);
    Route::get("/center-trainers/{centerTrainer}/users/{centerUser}/lessons", [\App\Http\Controllers\Api\Owner\TrainerUserController::class, "lessons"]);
    Route::get("/center-trainers/{centerTrainer}/users/{centerUser}/routines", [\App\Http\Controllers\Api\Owner\TrainerUserController::class, "routines"]);

    // 수업일지 패널 (회원별 정보의 PT 내역 카드, 대시보드 방금 작성된 수업 일지 행)과 첨부 링크 미리보기. 지금 센터 수업만 본다
    Route::get("/lessons/{lesson}", [\App\Http\Controllers\Api\Owner\LessonController::class, "show"]);
    Route::get("/lessons/{lesson}/link-preview", [\App\Http\Controllers\Api\Owner\LessonController::class, "linkPreview"])->middleware('throttle:link-preview');

    // 결제 내역. summary 가 {payment} 로 잡히지 않게 먼저 둔다. 결제 기록 남기기는 예약 수락으로 생긴 이용권에 현장 결제를 붙인다 (정해야할것 07-9)
    Route::get("/payments/summary", [\App\Http\Controllers\Api\Owner\PaymentController::class, "summary"]);
    Route::get("/payments", [\App\Http\Controllers\Api\Owner\PaymentController::class, "index"]);
    Route::post("/payments", [\App\Http\Controllers\Api\Owner\PaymentController::class, "store"]);
    Route::get("/payments/{payment}", [\App\Http\Controllers\Api\Owner\PaymentController::class, "show"]);
    Route::get("/payments/{payment}/receipt", [\App\Http\Controllers\Api\Owner\PaymentController::class, "receipt"]);
    Route::patch("/payments/{payment}/refund", [\App\Http\Controllers\Api\Owner\PaymentController::class, "refund"]);

    // 공지 이벤트 (숫자 카드와 분류 탭 건수, 표, 작성, 수정 폼, 수정, 삭제). summary 가 {notice} 경로보다 먼저 잡히게 앞에 둔다
    Route::get("/notices/summary", [\App\Http\Controllers\Api\Owner\NoticeController::class, "summary"]);
    Route::get("/notices", [\App\Http\Controllers\Api\Owner\NoticeController::class, "index"]);
    Route::post("/notices", [\App\Http\Controllers\Api\Owner\NoticeController::class, "store"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "show"]);
    Route::patch("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "update"]);
    Route::delete("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "destroy"]);

    // 대시보드 위 헬스장 문의 내역 패널 (목록, 미응답 칩 건수, 문의 상세, 답변 전송). 03 대시보드 문의 카드도 목록과 건수를 쓴다. summary 가 {inquiry} 경로보다 먼저 잡히게 앞에 둔다
    Route::get("/inquiries/summary", [\App\Http\Controllers\Api\Owner\InquiryController::class, "summary"]);
    Route::get("/inquiries", [\App\Http\Controllers\Api\Owner\InquiryController::class, "index"]);
    Route::get("/inquiries/{inquiry}", [\App\Http\Controllers\Api\Owner\InquiryController::class, "show"]);
    Route::patch("/inquiries/{inquiry}/answer", [\App\Http\Controllers\Api\Owner\InquiryController::class, "answer"]);

    // 회원 메시지 패널, 트레이너와 대화 패널. 패널을 열 때 대화를 열고 받은 id 로 메시지를 주고받는다
    Route::post("/conversations", [\App\Http\Controllers\Api\Owner\ConversationController::class, "store"]);
    Route::get("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Owner\MessageController::class, "index"]);
    Route::post("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Owner\MessageController::class, "store"])->middleware('throttle:message');
});

Route::post('/images', [\App\Http\Controllers\Api\ImageController::class, 'store'])->middleware('throttle:upload');

Route::post('/client-errors', [ClientErrorController::class, "store"])->middleware('throttle:client-error');

Route::post('/app-install-clicks', [\App\Http\Controllers\Api\AppInstallClickController::class, "store"])->middleware('throttle:install-click');
Route::post('/app-installs', [\App\Http\Controllers\Api\AppInstallController::class, "store"])->middleware('throttle:app-install');
