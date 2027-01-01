<?php

namespace App\Domains\Social\Http\Middleware;

use App\Domains\Social\Services\Moderation\ModerationGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCanSpeak
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(app(ModerationGate::class)->suspended($request->user()), 403, '暫停發言中，請至「發言處置與申訴」查看。');

        return $next($request);
    }
}
