<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\PtProduct;
use Illuminate\Database\Eloquent\Builder;

class PtProductController extends ApiController
{
    public function index(PtProductRequest $request)
    {
        $query = PtProduct::query()
            ->with(['trainer', 'center'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('trainer_id'), function (Builder $query) use ($request) {
                $query->where('trainer_id', $request->trainer_id);
            })
            ->when($request->filled('type'), function (Builder $query) use ($request) {
                $query->where('type', $request->type);
            })
            ->when($request->filled('is_visible'), function (Builder $query) use ($request) {
                $query->where('is_visible', $request->boolean('is_visible') ? 1 : 0);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            });

        $this->sortByRequest($query, $request);

        return PtProductResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(PtProduct $ptProduct)
    {
        return $this->success(PtProductResource::make($ptProduct->load(['trainer', 'center'])));
    }

    public function update(PtProductRequest $request, PtProduct $ptProduct)
    {
        $ptProduct->update([
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'subtitle' => $request->subtitle,
            'lesson_count' => $request->lesson_count,
            'lesson_minutes' => $request->lesson_minutes,
            'price' => $request->price,
            'valid_months' => $request->valid_months,
            'is_visible' => $request->boolean('is_visible') ? 1 : 0,
        ]);

        return $this->success(PtProductResource::make($ptProduct->refresh()->load(['trainer', 'center'])));
    }

    public function destroy(PtProductRequest $request)
    {
        PtProduct::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
