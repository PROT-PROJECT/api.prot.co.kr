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

Route::get("/centers", [\App\Http\Controllers\Api\CenterController::class, "index"]);
Route::get("/centers/{center}", [\App\Http\Controllers\Api\CenterController::class, "show"]);

Route::middleware('throttle:auth')->group(function () {
    Route::post("/admin/login", [\App\Http\Controllers\Api\AdminController::class, "login"]);
Route::post("/admin/password-reset/code", [\App\Http\Controllers\Api\AdminPasswordResetController::class, "store"])->middleware('throttle:admin-password-code');
Route::post("/admin/password-reset", [\App\Http\Controllers\Api\AdminPasswordResetController::class, "update"])->middleware('throttle:admin-password-reset');

    Route::post("/sign-up", [\App\Http\Controllers\Api\AuthController::class, "signUp"]);
    Route::post("/sign-in", [\App\Http\Controllers\Api\AuthController::class, "signIn"]);
    Route::post("/sign-in/restore", [\App\Http\Controllers\Api\AuthController::class, "restore"]);

    Route::prefix("/trainer")->group(function () {
        Route::post("/sign-up", [\App\Http\Controllers\Api\Trainer\AuthController::class, "signUp"]);
        Route::post("/sign-in", [\App\Http\Controllers\Api\Trainer\AuthController::class, "signIn"]);
        Route::post("/sign-in/restore", [\App\Http\Controllers\Api\Trainer\AuthController::class, "restore"]);
    });

    Route::prefix("/owner")->group(function () {
        Route::post("/business-numbers/verify", [\App\Http\Controllers\Api\Owner\AuthController::class, "verifyBusinessNumber"]);
        Route::post("/sign-up", [\App\Http\Controllers\Api\Owner\AuthController::class, "signUp"]);
        Route::post("/sign-in", [\App\Http\Controllers\Api\Owner\AuthController::class, "signIn"]);
        Route::post("/password-reset", [\App\Http\Controllers\Api\Owner\AuthController::class, "resetPassword"]);
    });
});

Route::post("/contact-verifications", [\App\Http\Controllers\Api\ContactVerificationController::class, "store"]);
Route::post("/contact-verifications/verify", [\App\Http\Controllers\Api\ContactVerificationController::class, "verify"])->middleware('throttle:verify');
Route::post("/trainer/contact-verifications", [\App\Http\Controllers\Api\Trainer\ContactVerificationController::class, "store"]);
Route::post("/trainer/contact-verifications/verify", [\App\Http\Controllers\Api\Trainer\ContactVerificationController::class, "verify"])->middleware('throttle:verify');
Route::post("/owner/contact-verifications", [\App\Http\Controllers\Api\Owner\ContactVerificationController::class, "store"]);
Route::post("/owner/contact-verifications/verify", [\App\Http\Controllers\Api\Owner\ContactVerificationController::class, "verify"])->middleware('throttle:verify');

Route::middleware(['user', 'record-app-usage'])->group(function () {
    Route::post("/logout", [\App\Http\Controllers\Api\AuthController::class, "logout"]);
    Route::post("/broadcasting/auth", [\Illuminate\Broadcasting\BroadcastController::class, "authenticate"]);
    Route::post("/renew-token", [\App\Http\Controllers\Api\AuthController::class, "renewToken"]);
    Route::get("/users/me", [\App\Http\Controllers\Api\UserController::class, "show"]);
    Route::get("/consent-records", [\App\Http\Controllers\Api\ConsentRecordController::class, "index"]);
    Route::delete("/users", [\App\Http\Controllers\Api\UserController::class, "destroy"]);
    Route::patch("/users/me", [\App\Http\Controllers\Api\UserController::class, "update"]);
    Route::post("/users/me/location-agreement", [\App\Http\Controllers\Api\UserController::class, "agreeLocation"]);
    Route::delete("/users/me/location-agreement", [\App\Http\Controllers\Api\UserController::class, "withdrawLocation"]);
    Route::get("/mypage", [\App\Http\Controllers\Api\MypageController::class, "show"]);
    Route::get("/growth", [\App\Http\Controllers\Api\GrowthController::class, "show"]);
    Route::patch("/growth/representative-title", [\App\Http\Controllers\Api\GrowthController::class, "updateRepresentativeTitle"]);
    Route::get("/points", [\App\Http\Controllers\Api\PointController::class, "show"]);
    Route::get("/points/histories", [\App\Http\Controllers\Api\PointController::class, "histories"]);
    Route::get("/coupons", [\App\Http\Controllers\Api\CouponController::class, "index"]);
    Route::post("/coupons/{coupon}/exchange", [\App\Http\Controllers\Api\CouponController::class, "exchange"])->withTrashed();
    Route::get("/user-coupons", [\App\Http\Controllers\Api\UserCouponController::class, "index"]);
    Route::get("/user-coupons/for-payment", [\App\Http\Controllers\Api\UserCouponController::class, "forPayment"]);
    Route::post("/center-users", [\App\Http\Controllers\Api\CenterUserController::class, "store"]);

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

    Route::get("/routines", [\App\Http\Controllers\Api\RoutineController::class, "index"]);
    Route::post("/workouts", [\App\Http\Controllers\Api\WorkoutController::class, "store"]);
    Route::get("/workouts/today", [\App\Http\Controllers\Api\WorkoutController::class, "today"]);
    Route::get("/health-consents", [\App\Http\Controllers\Api\PtHealthConsentController::class, "index"]);
    Route::patch("/pt-tickets/{ptTicket}/health-consent", [\App\Http\Controllers\Api\PtHealthConsentController::class, "update"]);
    Route::get("/workouts/{workout}", [\App\Http\Controllers\Api\WorkoutController::class, "show"]);
    Route::post("/workouts/{workout}/sets", [\App\Http\Controllers\Api\WorkoutSetController::class, "store"]);
    Route::post("/workouts/{workout}/pause", [\App\Http\Controllers\Api\WorkoutController::class, "pause"]);
    Route::post("/workouts/{workout}/resume", [\App\Http\Controllers\Api\WorkoutController::class, "resume"]);
    Route::post("/workouts/{workout}/end", [\App\Http\Controllers\Api\WorkoutController::class, "end"]);
    Route::post("/workouts/{workout}/record", [\App\Http\Controllers\Api\WorkoutController::class, "record"]);

    Route::get("/lessons", [\App\Http\Controllers\Api\LessonController::class, "index"]);
    Route::get("/lessons/{lesson}", [\App\Http\Controllers\Api\LessonController::class, "show"]);
    Route::get("/lesson-confirmations", [\App\Http\Controllers\Api\LessonConfirmationController::class, "index"]);
    Route::patch("/lessons/{lesson}/confirmation", [\App\Http\Controllers\Api\LessonConfirmationController::class, "update"]);
    Route::get("/lessons/{lesson}/link-preview", [\App\Http\Controllers\Api\LessonLinkPreviewController::class, "show"])->middleware('throttle:link-preview');
    Route::get("/lessons/{lesson}/satisfaction", [\App\Http\Controllers\Api\LessonSatisfactionController::class, "show"]);
    Route::patch("/lessons/{lesson}/satisfaction", [\App\Http\Controllers\Api\LessonSatisfactionController::class, "update"]);

    Route::post("/trainer-users", [\App\Http\Controllers\Api\TrainerUserController::class, "store"])->middleware('throttle:join-code');
    Route::get("/trainers", [\App\Http\Controllers\Api\TrainerController::class, "index"]);
    Route::get("/trainers/{trainer}", [\App\Http\Controllers\Api\TrainerController::class, "show"]);
    Route::get("/trainers/{trainer}/reviews", [\App\Http\Controllers\Api\ReviewController::class, "index"]);

    Route::get("/trainers/{trainer}/availabilities", [\App\Http\Controllers\Api\AvailabilityController::class, "index"]);
    Route::get("/trainers/{trainer}/availabilities/slots", [\App\Http\Controllers\Api\AvailabilityController::class, "slots"]);
    Route::get("/trainers/{trainer}/booking-options", [\App\Http\Controllers\Api\PtBookingController::class, "options"]);
    Route::get("/pt-bookings", [\App\Http\Controllers\Api\PtBookingController::class, "index"]);
    Route::post("/pt-bookings", [\App\Http\Controllers\Api\PtBookingController::class, "store"]);
    Route::post("/pt-bookings/orders", [\App\Http\Controllers\Api\PtBookingController::class, "storeOrder"]);
    Route::post("/pt-bookings/orders/confirm", [\App\Http\Controllers\Api\PtBookingController::class, "confirmOrder"]);
    Route::patch("/pt-bookings/{ptBooking}/cancel", [\App\Http\Controllers\Api\PtBookingController::class, "cancel"]);
    Route::get("/pt-bookings/{ptBooking}", [\App\Http\Controllers\Api\PtBookingController::class, "show"]);
    Route::get("/pt-bookings/{ptBooking}/slots", [\App\Http\Controllers\Api\PtBookingController::class, "slots"]);
    Route::patch("/pt-bookings/{ptBooking}/reschedule", [\App\Http\Controllers\Api\PtBookingController::class, "reschedule"]);

    Route::get("/consultations/available-times", [\App\Http\Controllers\Api\ConsultationController::class, "availableTimes"]);
    Route::post("/consultations", [\App\Http\Controllers\Api\ConsultationController::class, "store"]);
    Route::get("/consultations", [\App\Http\Controllers\Api\ConsultationController::class, "index"]);
    Route::get("/consultations/{consultation}", [\App\Http\Controllers\Api\ConsultationController::class, "show"]);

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

    Route::get("/notices", [\App\Http\Controllers\Api\NoticeController::class, "index"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\NoticeController::class, "show"]);
    Route::post("/notices/{notice}/view", [\App\Http\Controllers\Api\NoticeController::class, "view"])->middleware('throttle:view');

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
    Route::post("/push-tokens", [\App\Http\Controllers\Api\PushTokenController::class, "store"]);
    Route::delete("/push-tokens", [\App\Http\Controllers\Api\PushTokenController::class, "destroy"]);
});

Route::middleware('trainer')->prefix("/trainer")->group(function () {
    Route::post("/logout", [\App\Http\Controllers\Api\Trainer\AuthController::class, "logout"]);
    Route::post("/broadcasting/auth", [\Illuminate\Broadcasting\BroadcastController::class, "authenticate"]);
    Route::post("/renew-token", [\App\Http\Controllers\Api\Trainer\AuthController::class, "renewToken"]);
    Route::get("/trainers/me", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "show"]);
    Route::get("/consent-records", [\App\Http\Controllers\Api\ConsentRecordController::class, "index"]);
    Route::post("/trainers/me/location-agreement", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "agreeLocation"]);
    Route::delete("/trainers/me/location-agreement", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "withdrawLocation"]);
    Route::delete("/trainers", [\App\Http\Controllers\Api\Trainer\TrainerController::class, "destroy"]);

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

    Route::get("/pt-products", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "index"]);
    Route::post("/pt-products", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "store"]);
    Route::patch("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "update"]);
    Route::patch("/pt-products/{ptProduct}/visibility", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "visibility"]);
    Route::delete("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Trainer\PtProductController::class, "destroy"]);

    Route::get("/settlement", [\App\Http\Controllers\Api\Trainer\SettlementController::class, "index"]);
    Route::get("/payments", [\App\Http\Controllers\Api\Trainer\PaymentController::class, "index"]);

    Route::get("/users", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "index"]);
    Route::get("/users/{centerUser}", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "show"]);
    Route::patch("/users/{centerUser}/coaching-memo", [\App\Http\Controllers\Api\Trainer\TrainerUserController::class, "updateCoachingMemo"]);
    Route::get("/users/{centerUser}/direct-lesson", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "options"]);
    Route::post("/users/{centerUser}/direct-lesson", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "store"]);
    Route::delete("/lessons/{lesson}/direct", [\App\Http\Controllers\Api\Trainer\DirectLessonController::class, "destroy"]);

    Route::get("/routines", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "index"]);
    Route::post("/routines", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "store"]);
    Route::get("/routines/{routine}", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "show"]);
    Route::patch("/routines/{routine}", [\App\Http\Controllers\Api\Trainer\RoutineController::class, "update"]);
    Route::get("/exercises", [\App\Http\Controllers\Api\Trainer\ExerciseController::class, "index"]);
    Route::get("/library-exercises", [\App\Http\Controllers\Api\Trainer\LibraryExerciseController::class, "index"]);
    Route::post("/center-exercises", [\App\Http\Controllers\Api\Trainer\CenterExerciseController::class, "store"]);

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
    Route::post("/lessons/{lesson}/journal/exercises", [\App\Http\Controllers\Api\Trainer\LessonJournalExerciseController::class, "store"]);
    Route::get("/lessons/{lesson}/journal-drafts", [\App\Http\Controllers\Api\Trainer\LessonJournalDraftController::class, "index"]);
    Route::post("/lessons/{lesson}/journal-drafts", [\App\Http\Controllers\Api\Trainer\LessonJournalDraftController::class, "store"]);
    Route::get("/link-previews", [\App\Http\Controllers\Api\Trainer\LinkPreviewController::class, "show"])->middleware('throttle:link-preview');

    Route::get("/lesson-records", [\App\Http\Controllers\Api\Trainer\LessonRecordController::class, "index"]);
    Route::patch("/lesson-records/{lesson}/confirm", [\App\Http\Controllers\Api\Trainer\LessonRecordController::class, "confirm"]);
    Route::get("/lesson-confirmations", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "index"]);
    Route::patch("/lessons/{lesson}/no-show", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "noShow"]);
    Route::patch("/lessons/{lesson}/late-cancel", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "lateCancel"]);
    Route::patch("/lessons/{lesson}/restore", [\App\Http\Controllers\Api\Trainer\LessonAttendanceController::class, "restore"]);

    Route::get("/availabilities", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "index"]);
    Route::post("/availabilities", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "store"]);
    Route::patch("/availabilities/{availability}", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "update"]);
    Route::delete("/availabilities/{availability}", [\App\Http\Controllers\Api\Trainer\AvailabilityController::class, "destroy"]);
    Route::get("/pt-bookings", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "index"]);
    Route::get("/pt-bookings/{ptBooking}", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "show"]);
    Route::patch("/pt-bookings/{ptBooking}/accept", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "accept"]);
    Route::patch("/pt-bookings/{ptBooking}/reject", [\App\Http\Controllers\Api\Trainer\PtBookingController::class, "reject"]);

    Route::get("/profile", [\App\Http\Controllers\Api\Trainer\TrainerProfileController::class, "show"]);
    Route::patch("/profile", [\App\Http\Controllers\Api\Trainer\TrainerProfileController::class, "update"]);
    Route::patch("/booking-policy", [\App\Http\Controllers\Api\Trainer\BookingPolicyController::class, "update"]);

    Route::get("/satisfaction", [\App\Http\Controllers\Api\Trainer\SatisfactionController::class, "show"]);
    Route::patch("/satisfaction/check", [\App\Http\Controllers\Api\Trainer\SatisfactionController::class, "check"]);

    Route::get("/reviews/summary", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "summary"]);
    Route::get("/reviews", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "index"]);
    Route::patch("/reviews/{review}/reply", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "reply"]);
    Route::delete("/reviews/{review}/reply", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "deleteReply"]);
    Route::patch("/reviews/{review}/private", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "updatePrivate"]);
    Route::post("/reviews/{review}/reports", [\App\Http\Controllers\Api\Trainer\ReviewController::class, "report"]);

    Route::get("/notices", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "index"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "show"]);
    Route::post("/notices/{notice}/view", [\App\Http\Controllers\Api\Trainer\NoticeController::class, "view"])->middleware('throttle:view');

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

Route::middleware(['owner', 'usable-center'])->prefix("/owner")->group(function () {
    Route::withoutMiddleware('usable-center')->group(function () {
        Route::post("/logout", [\App\Http\Controllers\Api\Owner\AuthController::class, "logout"]);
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

    Route::get("/membership-products", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "index"]);
    Route::post("/membership-products", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "store"]);
    Route::patch("/membership-products/{membershipProduct}", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "update"]);
    Route::patch("/membership-products/{membershipProduct}/visibility", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "visibility"]);
    Route::patch("/membership-products/{membershipProduct}/pause-rule", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "pauseRule"]);
    Route::delete("/membership-products/{membershipProduct}", [\App\Http\Controllers\Api\Owner\MembershipProductController::class, "destroy"]);

    Route::get("/pt-products", [\App\Http\Controllers\Api\Owner\PtProductController::class, "index"]);
    Route::post("/pt-products", [\App\Http\Controllers\Api\Owner\PtProductController::class, "store"]);
    Route::patch("/pt-products/{ptProduct}", [\App\Http\Controllers\Api\Owner\PtProductController::class, "update"]);
    Route::patch("/pt-products/{ptProduct}/pause-rule", [\App\Http\Controllers\Api\Owner\PtProductController::class, "pauseRule"]);

    Route::get("/exercises", [\App\Http\Controllers\Api\Owner\ExerciseController::class, "index"]);
    Route::post("/center-exercises", [\App\Http\Controllers\Api\Owner\CenterExerciseController::class, "store"]);
    Route::delete("/center-exercises", [\App\Http\Controllers\Api\Owner\CenterExerciseController::class, "destroy"]);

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

    Route::get("/lessons/{lesson}", [\App\Http\Controllers\Api\Owner\LessonController::class, "show"]);
    Route::get("/lessons/{lesson}/link-preview", [\App\Http\Controllers\Api\Owner\LessonController::class, "linkPreview"])->middleware('throttle:link-preview');

    Route::get("/payments/summary", [\App\Http\Controllers\Api\Owner\PaymentController::class, "summary"]);
    Route::get("/payments", [\App\Http\Controllers\Api\Owner\PaymentController::class, "index"]);
    Route::post("/payments", [\App\Http\Controllers\Api\Owner\PaymentController::class, "store"]);
    Route::get("/payments/{payment}", [\App\Http\Controllers\Api\Owner\PaymentController::class, "show"]);
    Route::get("/payments/{payment}/receipt", [\App\Http\Controllers\Api\Owner\PaymentController::class, "receipt"]);
    Route::patch("/payments/{payment}/refund", [\App\Http\Controllers\Api\Owner\PaymentController::class, "refund"]);

    Route::get("/notices/summary", [\App\Http\Controllers\Api\Owner\NoticeController::class, "summary"]);
    Route::get("/notices", [\App\Http\Controllers\Api\Owner\NoticeController::class, "index"]);
    Route::post("/notices", [\App\Http\Controllers\Api\Owner\NoticeController::class, "store"]);
    Route::get("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "show"]);
    Route::patch("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "update"]);
    Route::delete("/notices/{notice}", [\App\Http\Controllers\Api\Owner\NoticeController::class, "destroy"]);

    Route::get("/inquiries/summary", [\App\Http\Controllers\Api\Owner\InquiryController::class, "summary"]);
    Route::get("/inquiries", [\App\Http\Controllers\Api\Owner\InquiryController::class, "index"]);
    Route::get("/inquiries/{inquiry}", [\App\Http\Controllers\Api\Owner\InquiryController::class, "show"]);
    Route::patch("/inquiries/{inquiry}/answer", [\App\Http\Controllers\Api\Owner\InquiryController::class, "answer"]);

    Route::post("/conversations", [\App\Http\Controllers\Api\Owner\ConversationController::class, "store"]);
    Route::get("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Owner\MessageController::class, "index"]);
    Route::post("/conversations/{conversation}/messages", [\App\Http\Controllers\Api\Owner\MessageController::class, "store"])->middleware('throttle:message');
});

Route::post('/images', [\App\Http\Controllers\Api\ImageController::class, 'store'])->middleware('throttle:upload');

Route::post('/client-errors', [ClientErrorController::class, "store"])->middleware('throttle:client-error');

Route::post('/app-install-clicks', [\App\Http\Controllers\Api\AppInstallClickController::class, "store"])->middleware('throttle:install-click');
Route::post('/app-installs', [\App\Http\Controllers\Api\AppInstallController::class, "store"])->middleware('throttle:app-install');
