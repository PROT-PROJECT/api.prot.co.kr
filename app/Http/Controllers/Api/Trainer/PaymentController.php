<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;

class PaymentController extends ApiController
{
    public function index()
    {
        $center = auth()->user()->getCurrentCenter();

        if ($center === null) {
            return PaymentResource::collection(collect());
        }

        $payments = Payment::query()
            ->with(['centerUser', 'ptBooking'])
            ->where('trainer_id', auth()->id())
            ->where('center_id', $center->id)
            ->paidWithin(today()->startOfMonth()->toDateString(), today()->endOfMonth()->toDateString())
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();

        return PaymentResource::collection($payments);
    }
}
