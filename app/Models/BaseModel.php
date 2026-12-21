<?php

namespace App\Models;

use App\Utils\Log;
use Illuminate\Database\Eloquent\Model;

abstract class BaseModel extends Model
{
    const ADMIN_TOGGLE_FIELDS = [];

    protected $guarded = ['id'];

    protected static function boot()
    {
        parent::boot();
        static::creating(function (BaseModel $model) {

        });
    }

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