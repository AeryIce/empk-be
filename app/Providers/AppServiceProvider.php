<?php

namespace App\Providers;

use App\Models\Foundation;
use App\Models\NewsPost;
use App\Models\School;
use App\Models\User;
use App\Policies\PanelContentPolicy;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->environment('production') || parse_url(config('app.url'), PHP_URL_SCHEME) === 'https') {
            URL::forceScheme('https');
        }

        Gate::policy(Foundation::class, PanelContentPolicy::class);
        Gate::policy(School::class, PanelContentPolicy::class);
        Gate::policy(NewsPost::class, PanelContentPolicy::class);
        Gate::define('view-panel-diagnostics', fn (User $user): bool => $user->isPanelModerator());
        Gate::define('manage-school-internals', fn (User $user): bool => $user->isPanelModerator());

        RateLimiter::for('staff-entry', function (Request $request): array {
            $limits = [Limit::perMinute(120)->by('bff:'.$request->ip())];
            if ($request->isMethod('POST')) {
                $field = $request->is('api/staff/session') ? 'email' : 'token';
                $value = $request->input($field);
                $bucket = $request->is('api/staff/invitations/check') ? 'invite-check' : $field;
                $limits[] = Limit::perMinute(8)->by($bucket.':'.hash('sha256', is_string($value) ? strtolower($value) : 'invalid'));
            }

            return $limits;
        });

        Event::listen(function (Logout $event): void {
            if ($event->guard === 'web' && $event->user instanceof User) {
                Log::info('panel.logout', ['user_id' => $event->user->getKey()]);
            }
        });
    }
}
