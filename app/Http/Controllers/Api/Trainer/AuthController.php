<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConsentDocument;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\AuthRequest;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use App\Traits\AuthenticatesByContact;
use App\Utils\StringUtils;

class AuthController extends ApiController
{
    use AuthenticatesByContact;

    public function signUp(AuthRequest $request)
    {
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);

        return $this->signUpByContact(Trainer::class, $contact, function () use ($data, $contact) {
            $trainer = Trainer::createWithTrainerCode([
                'name' => $data['name'],
                'gender' => $data['gender'],
                'contact' => $contact,
                'terms_agreed_at' => now()->toDateTimeString(),
            ]);

            TrainerProfile::query()->create(['trainer_id' => $trainer->id]);

            $trainer->recordConsent(ConsentDocument::TRAINER_TERMS);
            $trainer->recordConsent(ConsentDocument::TRAINER_PROFILE);

            return $trainer;
        }, fn () => Trainer::isContactSuspended($contact) ? Trainer::SUSPENDED_MESSAGE : null);
    }

    public function signIn(AuthRequest $request)
    {
        return $this->signInByContact(
            Trainer::class,
            StringUtils::extractNumber($request->contact),
            fn () => $this->success(['result' => self::SIGN_IN_NOT_REGISTERED]),
        );
    }

    public function renewToken()
    {
        return $this->respondWithRenewedToken();
    }

    public function logout()
    {
        auth()->logout();

        return $this->success();
    }
}
