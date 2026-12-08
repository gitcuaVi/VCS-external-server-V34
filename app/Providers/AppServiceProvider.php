<?php

namespace App\Providers;

use App\Models\TicketEvent;
use App\Models\TicketSyncSuspension;
use App\Services\Settings\RuntimeSettingsService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RuntimeSettingsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Sau reverse proxy HTTPS, request tới app là http. Nếu proxy không gửi
        // X-Forwarded-Proto thì link/asset sinh ra là http:// và bị trình duyệt
        // chặn (Mixed Content). APP_URL là https thì luôn sinh link https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // One pagination bar for every admin list, always visible (see the view).
        Paginator::defaultView('admin.partials.pagination');

        $this->configureApiRateLimits();
        $this->applyRuntimeSettings();

        View::composer('admin.partials.sync_tabs', static function ($view): void {
            $view->with('blockedTicketCount', TicketEvent::query()
                ->where('status', TicketEvent::STATUS_FAILED)
                ->distinct()
                ->count('ticket_id'));
            $view->with('suspendedTicketCount', TicketSyncSuspension::query()->count());
        });
    }

    /**
     * Admin overrides of whitelisted .env values. Queue workers never reboot, so
     * the settings are re-read (throttled) before every job.
     */
    private function applyRuntimeSettings(): void
    {
        $settings = $this->app->make(RuntimeSettingsService::class);
        $settings->apply();

        Queue::before(static function () use ($settings): void {
            $settings->apply();
        });
    }

    /** Per-IP request limits for the machine APIs (see config freshdesk.api_rate_limits). */
    private function configureApiRateLimits(): void
    {
        foreach (['webhooks', 'tickets', 'admin'] as $name) {
            RateLimiter::for("api-{$name}", static function (Request $request) use ($name): Limit {
                $perMinute = max(1, (int) config("freshdesk.api_rate_limits.{$name}", 60));

                return Limit::perMinute($perMinute)->by("api-{$name}:".$request->ip());
            });
        }
    }
}
