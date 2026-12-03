<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `staff.role:csr,inventory`: the page is for these roles (admin always passes). */
class StaffRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless($request->user()?->hasRole(...$roles), 403, 'Your role cannot open this page.');

        return $next($request);
    }
}
