<?php

namespace App\Domains\Companie\Http\Controllers\Frontend;

use App\Domains\Companie\Models\CompanieJobs;
use App\Domains\Companie\Models\Companies;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Class JobsController.
 */
class JobsController extends Controller
{
    /**
     * @return \Illuminate\View\View
     */
    public function index()
    {
        return view('frontend.jobs.index');
    }

    /**
     * @param Request $request
     * @param Companies $companie
     *
     * @return mixed
     */
    public function list(Request $request, Companies $companie)
    {
        if (!$companie->ownedBy($request->user())) {
            return redirect()
                ->route(homeRoute())
                ->withFlashDanger(__('You do not have access to do that.'));
        }

        return view('frontend.companie.jobs.index', [
            'companie' => $companie,
            'jobs' => $companie->jobs()->latest('id')->paginate(10),
        ]);
    }

    /**
     * @param Request $request
     * @param Companies $companie
     *
     * @return mixed
     */
    public function create(Request $request, Companies $companie)
    {
        if (!$companie->ownedBy($request->user())) {
            return redirect()
                ->route(homeRoute())
                ->withFlashDanger(__('You do not have access to do that.'));
        }

        abort_if(!$companie->active || $companie->blockade, 403);

        return view('frontend.companie.jobs.create', [
            'companie' => $companie,
            'types' => CompanieJobs::TYPES,
        ]);
    }

    /**
     * @param Request $request
     * @param CompanieJobs $job
     *
     * @return \Illuminate\View\View
     */
    public function show(CompanieJobs $job)
    {
        return view('frontend.jobs.show')
            ->with('job', $job)
            ->with('companie', $job->companie());
    }
}
