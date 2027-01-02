<?php

namespace App\Domains\Companie\Http\Controllers\Api;

use App\Domains\Companie\Http\Requests\Api\StoreCompanieRequest;
use App\Domains\Companie\Http\Resources\CompanieResource;
use App\Domains\Companie\Services\CompanieService;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Storage;

/**
 * Class CompaniesController.
 */
class CompaniesController extends Controller
{
    /**
     * @var CompanieService
     */
    protected $service;

    /**
     * CompaniesController constructor.
     *
     * @param CompanieService $service
     */
    public function __construct(CompanieService $service)
    {
        $this->service = $service;
    }

    public function store(StoreCompanieRequest $request): CompanieResource
    {
        $data = $request->validated();
        $data['model_id'] = $request->user()->id;
        $stored = [];

        try {
            foreach (['logo', 'banner', 'pictures'] as $field) {
                if (!$request->hasFile($field)) {
                    continue;
                }

                $files = $field === 'pictures' ? $request->file($field) : [$request->file($field)];
                $images = [];
                foreach ($files as $file) {
                    $path = $file->store("companie/$field", 'public');
                    if (!$path) {
                        throw new \RuntimeException('Company image could not be saved.');
                    }
                    $stored[] = $path;
                    $images[] = ['storage' => $path];
                }
                $data[$field] = $field === 'pictures' ? $images : $images[0];
            }

            $company = $this->service->store($data);
        } catch (\Throwable $exception) {
            if ($stored) {
                Storage::disk('public')->delete($stored);
            }
            throw $exception;
        }

        return new CompanieResource($company);
    }
}
