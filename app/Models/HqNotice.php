<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

// 본사가 대표에게 보내는 공지. 센터 공지(Notice)와 달리 회원, 트레이너에게는 보이지 않는다
class HqNotice extends BaseModel
{
    use SoftDeletes;

    protected $guarded = ['id'];
}
