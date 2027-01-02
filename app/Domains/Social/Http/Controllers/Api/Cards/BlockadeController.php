<?php

namespace App\Domains\Social\Http\Controllers\Api\Cards;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class BlockadeController extends Controller
{
    public function unsupported(): JsonResponse
    {
        return response()->json(['message' => '未開放直接封鎖，請透過檢舉及後台複核流程處理。'], 410);
    }
}
