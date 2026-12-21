<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ConsultationRequest;
use App\Http\Resources\ConsultationResource;
use App\Models\Consultation;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ConsultationController extends ApiController
{
    public function index(ConsultationRequest $request)
    {
        $query = Consultation::query()
            ->with('centerUser')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('word'), function (Builder $query) use ($request) {
                $query->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('name', $request->word));
            })
            ->filterBy(Arr::except($request->validated(), 'word'));

        $this->sortByRequest($query, $request);

        return ConsultationResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Consultation $consultation)
    {
        return $this->success(ConsultationResource::make($consultation->load('centerUser')));
    }

    public function update(ConsultationRequest $request, Consultation $consultation)
    {
        $consultation->update([
            'purpose' => $request->purpose,
            'visited_at' => Carbon::parse($request->visited_at)->format('Y-m-d H:i:s'),
            'description' => $request->description,
            'status' => $request->status,
            'reject_reason' => $request->reject_reason,
        ]);

        return $this->success(ConsultationResource::make($consultation->refresh()->load('centerUser')));
    }

    public function destroy(ConsultationRequest $request)
    {
        Consultation::query()->whereIn('id', $request->ids)->delete();

        return $this->success();
    }
}
