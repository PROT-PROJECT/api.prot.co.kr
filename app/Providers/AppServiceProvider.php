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
    public function register()
    {
    }

    public function boot()
    {
        Validator::resolver(fn ($translator, $data, $rules, $messages, $attributes) => new JosaValidator($translator, $data, $rules, $messages, $attributes));

        Relation::enforceMorphMap([
            ...AuthUtils::getMorphMap(),
            'center' => Center::class,
            'image' => Image::class,
            'message' => Message::class,
            'trainer_profile' => TrainerProfile::class,
            'availability' => Availability::class,
            'check_in' => CheckIn::class,
            'conversation' => Conversation::class,
            'consultation' => Consultation::class,
            'inquiry' => Inquiry::class,
            'lesson' => Lesson::class,
            'lesson_journal' => LessonJournal::class,
            'notice' => Notice::class,
            'pt_booking' => PtBooking::class,
            'review' => Review::class,
            'routine' => Routine::class,
            'trainer_user' => TrainerUser::class,
        ]);
    }
}
