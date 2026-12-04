<?php

namespace App\Http\Middleware;

use App\Models\Team;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ProtectPayrollResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::encryptHistory();

        /** @var Team $team */
        $team = $request->route('payroll_team');
        Inertia::share('payrollTeam', Inertia::always($team->only(['id', 'name'])));

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
