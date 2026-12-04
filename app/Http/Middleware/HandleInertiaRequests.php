<?php

namespace App\Http\Middleware;

use App\Models\Team;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $shared = parent::share($request);

        if ($request->hasSession() && $request->session()->has('payroll_error_team_id')) {
            $shared['errors'] = Inertia::always(fn () => $this->resolvePayrollValidationErrors($request));
        }

        return [
            ...$shared,
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentTeam' => fn () => $user?->currentTeam ? $user->toUserTeam($user->currentTeam) : null,
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
        ];
    }

    private function resolvePayrollValidationErrors(Request $request): object
    {
        $team = $request->route('payroll_team');

        if (! $request->routeIs('payroll.*') || ! $team instanceof Team || $team->id !== $request->session()->get('payroll_error_team_id')) {
            return (object) [];
        }

        return $this->resolveValidationErrors($request);
    }
}
