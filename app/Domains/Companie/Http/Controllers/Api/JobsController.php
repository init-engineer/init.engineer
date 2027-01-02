<?php

namespace App\Domains\Companie\Http\Controllers\Api;

use App\Domains\Companie\Http\Requests\Api\StoreJobRequest;
use App\Domains\Companie\Models\Companies;
use App\Domains\Companie\Services\CompanieJobService;
use App\Http\Controllers\Controller;

class JobsController extends Controller
{
    public function store(StoreJobRequest $request, CompanieJobService $service)
    {
        $data = $request->validated();
        $company = Companies::find($data['companie_id']) ?? abort(404);
        abort_unless($company->ownedBy($request->user()) && $company->active && !$company->blockade, 403);

        $data['model_id'] = $request->user()->id;
        $job = $service->store($data);

        if ($request->expectsJson()) {
            return response()->json(['data' => $job->only('uuid', 'name', 'type', 'content', 'pay')], 201);
        }

        return redirect()->route('frontend.companie.jobs.index', $company->uuid)
            ->withFlashSuccess('職缺草稿已儲存。');
    }
}
