<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\MembershipProductRequest;
use App\Http\Resources\MembershipProductResource;
use App\Models\MembershipProduct;
use Illuminate\Database\Eloquent\Builder;

class MembershipProductController extends ApiController
{
    public function index(MembershipProductRequest $request)
    {
        $query = MembershipProduct::query()
            ->with('center')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->where('name', 'like', '%' . $request->word . '%');
            })
            ->when($request->filled('is_visible'), function (Builder $query) use ($request) {
                $query->where('is_visible', $request->boolean('is_visible') ? 1 : 0);
            });

        $this->sortByRequest($query, $request);

        return MembershipProductResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(MembershipProduct $membershipProduct)
    {
        return $this->success(MembershipProductResource::make($membershipProduct->load('center')));
    }

    public function update(MembershipProductRequest $request, MembershipProduct $membershipProduct)
    {
        $membershipProduct->update([
            'name' => $request->name,
            'months' => $request->months,
            'price' => $request->price,
            'is_visible' => $request->boolean('is_visible') ? 1 : 0,
        ]);

        return $this->success(MembershipProductResource::make($membershipProduct->refresh()->load('center')));
    }

    public function destroy(MembershipProductRequest $request)
    {
        MembershipProduct::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
