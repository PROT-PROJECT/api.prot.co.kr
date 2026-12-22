<?php

namespace App\Models;

use App\Utils\Log;
use Illuminate\Database\Eloquent\Model;

abstract class BaseModel extends Model
{
    /*
     * 관리자 목록 토글(AdminIndex 가 0, 1 로 보내는 칸) 가운데 공용 수정(PATCH /api/admin/update)으로 바꿀 수 있는 칸.
     * 비어 있으면 공용 수정으로 아무 칸도 바꾸지 않는다. 그 밖의 칸은 모델마다의 관리자 수정 API 로 바꾼다 (AdminUtilController::update)
     */
    const ADMIN_TOGGLE_FIELDS = [];

    protected $guarded = ['id'];

    protected static function boot()
    {
        parent::boot();
        static::creating(function (BaseModel $model) {

        });
    }

    // toArray시 타임존 변경되는것을 방지
    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function hasAuthority()
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }
        if ($user instanceof Admin) {
            return true;
        }
        // user_id 는 users(회원)를 가리킨다. 트레이너, 대표는 id 가 같은 회원의 행에 권한이 없다
        if (!$user instanceof User) {
            return false;
        }
        if ($this instanceof User) {
            return $this->id === $user->id;
        }
        if($this->user_id === null){
            Log::warning('user_id is null', [
                'model' => static::class
            ]);
        }
        return $this->user_id === $user->id;
    }

    protected static function getNextOrder()
    {
        $max = static::query()->max('order');
        return $max ? $max + 1 : 1;
    }

    public function getPrev()
    {
        return static::where('id', '<', $this->id)
            ->orderBy('id', 'desc')
            ->first();
    }

    public function getNext()
    {
        return static::where('id', '>', $this->id)
            ->orderBy('id', 'asc')
            ->first();
    }
}