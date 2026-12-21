<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ContactVerificationController as UserContactVerificationController;
use App\Models\Trainer;

class ContactVerificationController extends UserContactVerificationController
{
    protected const ACCOUNT_CLASS = Trainer::class;
}
