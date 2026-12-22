<?php

namespace App\Http\Resources;

use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 공지, 이벤트 (13). 회원, 트레이너 소식 목록과 게시글, 대표 목록과 수정 폼, 관리자가 같이 쓴다.
 * 행과 게시글 날짜는 published_at, 대표 목록 게시일은 published_at (임시저장은 created_at), 기간 줄과 배너 "~ 5월 31일까지" 는 started_on, ended_on 으로 프론트가 만든다
 */
/** @mixin Notice */
class NoticeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'published_at' => $this->published_at,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'is_banner' => $this->is_banner,
            'is_push' => $this->is_push,
            'audiences' => $this->audiences,
            'created_at' => $this->created_at,
            // 게시 상태. 저장하지 않고 게시 시각, 기간 끝과 지금 시각으로 계산한다
            'status' => $this->getStatus(),
            'imgs' => $this->imgs()->useMedia(),
            // 작성한 대표. 탈퇴한 대표도 이름이 보인다 (대표 목록, 관리자에서 싣는다)
            'owner' => OwnerResource::make($this->whenLoaded('owner')),
            // 관리자 목록, 상세만 싣는다. 대표 한 명이 여러 지점을 가질 수 있어 작성자로는 센터를 알 수 없다
            'center' => CenterResource::make($this->whenLoaded('center')),
            // 조회수 (대표 목록, 관리자에서 센다. 회원, 트레이너 경로에는 없다)
            'view_count' => $this->whenCounted('views'),
        ];
    }
}
