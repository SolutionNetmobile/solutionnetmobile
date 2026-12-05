<?php

namespace App\Providers;

use App\Enums\Role;
use App\Models\User;
use App\Services\Ai\AnthropicClaudeGateway;
use App\Services\Ai\ClaudeGateway;
use App\Services\Ai\Gateway\GatewayError;
use App\Services\PublicContentService;
use App\Services\SettingsService;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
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
        $this->app->singleton(SettingsService::class);
        $this->app->singleton(PublicContentService::class);

        $this->app->bind(ClaudeGateway::class, fn (): ClaudeGateway => new AnthropicClaudeGateway(
            baseUrl: config('ai.base_url'),
            timeoutSeconds: (float) config('ai.timeout'),
            maxRetries: (int) config('ai.max_retries'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // The super administrator implicitly holds every permission (if active).
        Gate::before(function (User $user): ?bool {
            return $user->is_active && $user->hasRole(Role::SuperAdmin->value) ? true : null;
        });

        RateLimiter::for('contact', function (Request $request): array {
            return [
                Limit::perMinute(3)->by($request->ip()),
                Limit::perDay(20)->by($request->ip()),
            ];
        });

        // Gateway API: per AI customer (authenticated before the limiter), in the contract's error format.
        RateLimiter::for('ai-gateway', function (Request $request): Limit {
            return Limit::perMinute((int) config('ai.gateway_requests_per_minute'))
                ->by('ai-customer:'.$request->attributes->get('ai_customer')?->id)
                ->response(fn (Request $request, array $headers): JsonResponse => (new GatewayError(
                    'Trop de demandes en peu de temps. Réessayez dans un instant.',
                    'rate_limited',
                ))->toResponse((int) ($headers['Retry-After'] ?? 60)));
        });

        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
            }
        });
    }
}
