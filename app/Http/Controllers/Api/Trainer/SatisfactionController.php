<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;

class SatisfactionController extends ApiController
{
    public function show()
    {
        $trainer = auth()->user();

        return $this->success([
            'satisfied_user_count' => $trainer->getSatisfiedUserCount(),
            'new_count' => $trainer->getNewSatisfactionCount(),
            'keyword_counts' => $trainer->getKeywordCounts(),
        ]);
    }

    public function check()
    {
        auth()->user()->trainerProfile->update(['satisfaction_checked_at' => now()->format('Y-m-d H:i:s')]);

        return $this->success();
    }
}
