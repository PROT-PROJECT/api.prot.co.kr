<?php

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('users.{userId}', fn (User|Trainer|Owner $account, string $userId) => $account instanceof User && (string) $account->id === $userId);

Broadcast::channel('trainers.{trainerId}', fn (User|Trainer|Owner $account, string $trainerId) => $account instanceof Trainer && (string) $account->id === $trainerId);

Broadcast::channel('owners.{ownerId}', fn (User|Trainer|Owner $account, string $ownerId) => $account instanceof Owner && (string) $account->id === $ownerId);
