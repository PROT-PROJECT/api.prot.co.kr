<?php

namespace App\Providers;

use App\Models\Availability;
use App\Models\Center;
use App\Models\CheckIn;
use App\Models\Consultation;
use App\Models\Conversation;
use App\Models\Image;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Message;
use App\Models\Notice;
use App\Models\PtBooking;
use App\Models\Review;
use App\Models\Routine;
use App\Models\TrainerProfile;
use App\Models\TrainerUser;
use App\Utils\AuthUtils;
use App\Utils\JosaValidator;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        //
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // 검증 문구의 조사 표기('(은)는' 등)를 필드 이름에 맞는 조사로 바꾸는 검증기를 기본으로 쓴다
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new JosaValidator($translator, $data, $rules, $messages, $attributes));

        /*
         * morph 칸(*_type)에 클래스 이름 대신 넣는 값. 계정(알림, 알림설정, 기기 토큰, 오류 기록의 account, 메시지의 sender),
         * 미디어 주인(media.model_type), 알림이 가리키는 행(notifications.notifiable_type)이 쓴다.
         * 여기 없는 모델을 morph 칸에 넣으면 ClassMorphViolationException 이 나므로, 새 모델을 알림이 가리키는 행이나 미디어 주인으로 쓰면 여기 더한다
         */
        Relation::enforceMorphMap([
            // 계정 (user, trainer, owner, admin). 계정 종류마다의 값은 AuthUtils 한 곳에 둔다
            ...AuthUtils::getMorphMap(),
            'center' => Center::class,
            'image' => Image::class,
            'message' => Message::class,
            'trainer_profile' => TrainerProfile::class,
            'availability' => Availability::class,
            'check_in' => CheckIn::class,
            'conversation' => Conversation::class,
            // 상담 수락, 반려 알림이 가리키는 행 (05)
            'consultation' => Consultation::class,
            // 문의 답변 알림이 가리키는 행이자 첨부 사진의 주인 (14)
            'inquiry' => Inquiry::class,
            'lesson' => Lesson::class,
            'membership_pause' => \App\Models\MembershipPause::class,
            // 수업일지 도착 알림이 가리키는 행 (08)
            'lesson_journal' => LessonJournal::class,
            // 게시 알림이 가리키는 행이자 첨부 이미지의 주인 (13)
            'notice' => Notice::class,
            'pt_booking' => PtBooking::class,
            'review' => Review::class,
            // 루틴 시작 알림이 가리키는 행 (09 회원 일지 반복 / 알림)
            'routine' => Routine::class,
            // 담당 회원 등록 알림이 가리키는 행 (11)
            'trainer_user' => TrainerUser::class,
        ]);
    }
}
