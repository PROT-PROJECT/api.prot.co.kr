<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;

// 내 약관·동의 관리 (회원, 트레이너). 로그인한 계정의 동의 기록만 최근 것부터 돌려준다
class ConsentRecordController extends ApiController
{
    public function index()
    {
        $records = auth()->user()->consentRecords()->with('center')->orderByDesc('agreed_at')->orderByDesc('id')->get();

        return $this->success($records->map(fn ($record) => [
            'document' => $record->document,
            'label' => ConsentDocument::getLabel($record->document),
            'version' => $record->version,
            'center_name' => $record->center?->name,
            'agreed_at' => $record->agreed_at,
            'withdrawn_at' => $record->withdrawn_at,
        ]));
    }
}
