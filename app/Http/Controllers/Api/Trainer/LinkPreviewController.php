<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\LinkPreviewRequest;
use App\Services\LinkPreview;

class LinkPreviewController extends ApiController
{
    public function show(LinkPreviewRequest $request, LinkPreview $linkPreview)
    {
        return $this->success($linkPreview->getPreview($request->url));
    }
}
