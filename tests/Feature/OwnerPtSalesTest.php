<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\BaseTestCase;

// 대표 웹 현장 결제 등록
class OwnerPtSalesTest extends BaseTestCase
{
    #[Test]
    public function 현장_결제를_등록하면_이용권과_결제가_생기고_판매_담당자가_남는다()
    {
        [$owner, $center, $trainer, $seller, $centerUser] = $this->seedCenter();
        $product = PtProduct::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'lesson_count' => 20, 'price' => 1100000]);

        $this->actingAs($owner)
            ->json('post', "/api/owner/center-users/{$centerUser->id}/pt-sales", ['pt_product_id' => $product->id, 'seller_trainer_id' => $seller->id, 'method' => 'CASH'])
            ->assertStatus(200);

        $ticket = PtTicket::query()->sole();
        $payment = Payment::query()->sole();
        $this->assertSame([$centerUser->id, $trainer->id, 20], [$ticket->center_user_id, $ticket->trainer_id, $ticket->lesson_count]);
        $this->assertSame([$ticket->id, $trainer->id, $seller->id, 1100000], [$payment->pt_ticket_id, $payment->trainer_id, $payment->seller_trainer_id, (int) $payment->amount]);
        $this->assertTrue(TrainerUser::query()->where('trainer_id', $trainer->id)->where('center_user_id', $centerUser->id)->exists());
    }

    #[Test]
    public function 다른_센터_회원과_판매_담당자_0원_상품_현금_할부는_거절한다()
    {
        [$owner, $center, $trainer, $seller, $centerUser] = $this->seedCenter();
        $product = PtProduct::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'price' => 1100000]);
        $freeProduct = PtProduct::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'price' => 0]);
        $body = ['pt_product_id' => $product->id, 'seller_trainer_id' => $seller->id, 'method' => 'CASH'];
        $uri = "/api/owner/center-users/{$centerUser->id}/pt-sales";
        $this->actingAs($owner);

        $this->json('post', '/api/owner/center-users/' . CenterUser::factory()->create()->id . '/pt-sales', $body)->assertStatus(403);
        $this->json('post', $uri, [...$body, 'seller_trainer_id' => Trainer::factory()->create()->id])->assertStatus(403);
        $this->json('post', $uri, [...$body, 'pt_product_id' => $freeProduct->id])->assertStatus(403);
        $this->json('post', $uri, [...$body, 'installment_months' => 3])->assertStatus(403);
        $this->assertSame(0, PtTicket::query()->count());
    }

    private function seedCenter(): array
    {
        $owner = Owner::factory()->create();
        $center = Center::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['center_id' => $center->id]);
        [$trainer, $seller] = Trainer::factory()->count(2)->create()->each(
            fn (Trainer $trainer) => CenterTrainer::query()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE, 'joined_on' => today()->toDateString()])
        )->all();

        return [$owner, $center, $trainer, $seller, CenterUser::factory()->create(['center_id' => $center->id])];
    }
}
