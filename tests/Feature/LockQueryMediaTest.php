<?php

namespace Tests\Feature;

use App\Models\Trainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LockQueryMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_locking_query_does_not_load_media(): void
    {
        $id = Trainer::factory()->create()->id;

        $this->assertFalse(Trainer::query()->whereKey($id)->sharedLock()->first()->relationLoaded('media'));
        $this->assertFalse(Trainer::withTrashed()->lockForUpdate()->find($id)->relationLoaded('media'));
        $this->assertTrue(Trainer::query()->find($id)->relationLoaded('media'));
    }
}
