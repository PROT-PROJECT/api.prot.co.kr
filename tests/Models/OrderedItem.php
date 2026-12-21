<?php

namespace Tests\Models;

use App\Models\BaseModel;
use App\Traits\AutoOrder;
use App\Traits\HasViewCount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OrderedItem extends BaseModel
{
    use AutoOrder, HasViewCount;

    const ADMIN_TOGGLE_FIELDS = ['is_active'];

    protected $table = 'ordered_items';

    public static function createTable(): void
    {
        if (!Schema::hasTable('ordered_items')) {
            Schema::create('ordered_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('title')->nullable();
                $table->boolean('is_active')->default(false);
                $table->unsignedInteger('order');
                $table->unsignedInteger('view_count')->default(0);
                $table->timestamps();
            });

            if (DB::transactionLevel() > 0 && !DB::getPdo()->inTransaction()) {
                DB::rollBack();
                DB::beginTransaction();
            }
        }

        foreach ([self::class, DescendingOrderedItem::class] as $class) {
            $alias = 'App\\Models\\' . class_basename($class);

            if (!class_exists($alias, false)) {
                class_alias($class, $alias);
            }
        }
    }

    public static function clearRows(): void
    {
        static::query()->delete();
    }
}
