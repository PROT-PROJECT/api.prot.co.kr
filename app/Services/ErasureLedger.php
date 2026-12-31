<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/*
 * 개인정보를 지운 계정의 목록. DB 백업을 복원해도 남게 DB 밖의 비공개 저장소(filesystems.disks.erasures)에 계정 하나에 파일 하나로 둔다.
 * 계정 종류와 번호, 지운 시각만 적는다. 이름, 연락처는 적지 않는다
 */
class ErasureLedger
{
    private const DISK = 'erasures';

    // 남기지 못해도 삭제는 계속한다. 빠진 것은 accounts:reapply-erasures --record 로 DB 에서 다시 채운다.
    // 복원 뒤 같은 번호가 다른 계정에 다시 쓰일 수 있어 만든 시각까지 파일 이름에 넣는다
    public static function record(Model $account, ?string $erasedAt = null): bool
    {
        try {
            $path = "{$account->getMorphClass()}/{$account->getKey()}_{$account->created_at?->getTimestamp()}.json";
            $disk = Storage::disk(self::DISK);

            if (!$disk->exists($path)) {
                $disk->put($path, json_encode(['erased_at' => $erasedAt ?? now()->format('Y-m-d H:i:s')]));
            }

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    // [계정 모델, 지운 시각] 목록. DB 에 없는 계정과, 번호는 같지만 만든 시각이 다른 계정은 뺀다
    public static function accounts(): iterable
    {
        foreach (Storage::disk(self::DISK)->allFiles() as $path) {
            if (!preg_match('#^(\w+)/(\d+)_(\d+)\.json$#', $path, $found)) {
                continue;
            }

            $accountClass = Relation::getMorphedModel($found[1]);
            $account = $accountClass ? $accountClass::withTrashed()->find((int) $found[2]) : null;
            $erasedAt = json_decode(Storage::disk(self::DISK)->get($path), true)['erased_at'] ?? null;

            if ($account && $erasedAt && $account->created_at?->getTimestamp() === (int) $found[3]) {
                yield [$account, Carbon::parse($erasedAt)];
            }
        }
    }
}
