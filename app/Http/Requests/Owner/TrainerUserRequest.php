<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Trainer\TrainerUserRequest as TrainerTrainerUserRequest;

class TrainerUserRequest extends BaseFormRequest
{
    public function index()
    {
        return TrainerTrainerUserRequest::listRules();
    }

    public function lessons()
    {
        return DashboardRequest::pageRules();
    }

    public function routines()
    {
        return DashboardRequest::pageRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
