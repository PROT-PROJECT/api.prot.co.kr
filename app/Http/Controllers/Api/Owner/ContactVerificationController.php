<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ContactVerificationController as UserContactVerificationController;
use App\Models\Owner;

class ContactVerificationController extends UserContactVerificationController
{
    protected const ACCOUNT_CLASS = Owner::class;
}
