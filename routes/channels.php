<?php

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| 채팅 실시간 채널 (12 메시지, 정해야할것 12-B). 보내는 이벤트는 App\Events\MessageSent 다.
| 채널 인증은 가드마다 둔 broadcasting/auth 가 한다 (회원 /api, 트레이너 /api/trainer, 대표 /api/owner, routes/api.php).
| 그 요청의 가드 계정(회원 User, 트레이너 Trainer, 대표 Owner)이 아래 함수의 첫 값으로 오고, 내 계정 채널만 듣게 한다.
| 채널 이름의 id 는 글자로 오므로 글자로 비교한다 (숫자가 아닌 값이 와도 오류 없이 거절한다)
|
*/

Broadcast::channel('users.{userId}', fn (User|Trainer|Owner $account, string $userId) => $account instanceof User && (string) $account->id === $userId);

Broadcast::channel('trainers.{trainerId}', fn (User|Trainer|Owner $account, string $trainerId) => $account instanceof Trainer && (string) $account->id === $trainerId);

Broadcast::channel('owners.{ownerId}', fn (User|Trainer|Owner $account, string $ownerId) => $account instanceof Owner && (string) $account->id === $ownerId);
