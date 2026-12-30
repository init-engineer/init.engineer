<?php

namespace App\Domains\Social\Http\Middleware;

use App\Domains\Social\Models\Cards;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCardIsNotBlocked
{
    public function handle(Request $request, Closure $next): Response
    {
        $card = $request->route('card');
        abort_unless($card instanceof Cards && $card->isPublish(), 404);

        return $next($request);
    }
}
