<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\Trainer\TrainerUserRequest as TrainerTrainerUserRequest;

// 대표 웹 트레이너 관리의 회원 리스트 패널, 회원별 정보 패널의 PT 내역, 작성된 루틴 패널
class TrainerUserRequest extends BaseFormRequest
{
    // 트레이너앱 회원 목록과 같은 칩, 검색어다
    public function index()
    {
        return TrainerTrainerUserRequest::listRules();
    }

    // PT 내역, 작성된 루틴은 대시보드 목록과 같은 페이지 규칙이다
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
