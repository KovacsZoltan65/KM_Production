<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\TrimStrings;

/** Capture before normal trimming; only RmaRequest may restore the command key. */
final class PreserveRmaCommandInput extends TrimStrings
{
    public function handle($request, Closure $next)
    {
        $request->attributes->set(self::class, $request->input('idempotency_key'));

        return parent::handle($request, $next);
    }
}
