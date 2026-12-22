<?php

namespace Tests\Models;

use App\Models\BaseModel;
use App\Traits\AutoOrder;
use App\Traits\HasViewCount;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 공용 기능(AdminUtilController, AutoOrder, HasViewCount) 테스트 전용 모델. AutoOrder 기본 방향(작은 값이 먼저)이다.
 * 표는 마이그레이션에 두지 않고 테스트가 createTable() 로 만들고, 테스트가 끝나면 clearRows() 로 행을 비운다
 */
class OrderedItem extends BaseModel
{
    use AutoOrder, HasViewCount;

    // 공용 수정 테스트의 목록 체크박스
    const ADMIN_TOGGLE_FIELDS = ['is_active'];

    protected $table = 'ordered_items';

    /*
     * 테스트 데이터를 넣기 전(afterRefreshingDatabase)에 부른다.
     * MySQL 테스트 DB 는 RefreshDatabase 가 표를 처음 한 번만 다시 만들어 앞 테스트가 만든 이 표가 남아 있으므로 있으면 만들지 않는다
     */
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

            // MySQL 은 표를 만드는 문장이 열린 트랜잭션을 바로 커밋한다. 테스트 트랜잭션을 다시 열어 이 뒤의 쓰기가 테스트 끝에 되돌려지게 한다
            if (DB::transactionLevel() > 0 && !DB::getPdo()->inTransaction()) {
                DB::rollBack();
                DB::beginTransaction();
            }
        }

        // AdminUtilController 는 model_url 의 자원 이름으로 App\Models 아래 클래스를 찾으므로 그 이름으로도 부를 수 있게 한다
        foreach ([self::class, DescendingOrderedItem::class] as $class) {
            $alias = 'App\\Models\\' . class_basename($class);

            if (!class_exists($alias, false)) {
                class_alias($class, $alias);
            }
        }
    }

    // 표가 테스트 사이에 남으므로 테스트가 끝날 때 행을 비운다 (TRUNCATE 는 MySQL 에서 커밋을 일으켜 쓰지 않는다)
    public static function clearRows(): void
    {
        static::query()->delete();
    }
}
