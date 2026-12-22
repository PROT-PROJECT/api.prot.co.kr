<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LinkPreviewRequest;
use App\Services\LinkPreview;

/*
 * 수업일지 추가 PT 일지 링크 시트의 미리보기 (Figma 수정본 1013:6127, 정해야할것 트레이너-19).
 * 붙여 넣은 주소의 제목, 출처, 대표 이미지를 서버가 읽어준다. 읽지 못한 값은 null 이다 (LinkPreview)
 */
class LinkPreviewController extends ApiController
{
    public function show(LinkPreviewRequest $request, LinkPreview $linkPreview)
    {
        return $this->success($linkPreview->getPreview($request->url));
    }
}
