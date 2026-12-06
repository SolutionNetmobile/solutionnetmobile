<?php

namespace App\Http\Middleware;

use App\Services\Ai\AiCustomerService;
use App\Services\Ai\Gateway\GatewayError;
use App\Services\Ai\Gateway\SourceGuard;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gateway API: the caller is the AI customer whose token is in the
 * X-Netmobile-Token header (never in the URL, never logged). A dedicated
 * header leaves Authorization free for the recette's HTTP password. Declared
 * as an authentication middleware so that it runs before the rate limiter.
 *
 * Failed attempts are throttled per IP address; a valid token always passes,
 * since every customer may call from the same platform. A token is refused
 * from an address outside the customer's allowed sources, when it has some.
 */
class AuthenticateAiCustomer implements AuthenticatesRequests
{
    public const string HEADER = 'X-Netmobile-Token';

    /**
     * Failed authentications allowed per minute and per IP address.
     */
    public const int MAX_FAILURES_PER_MINUTE = 20;

    public function __construct(
        private readonly AiCustomerService $customers,
        private readonly SourceGuard $sources,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->header(self::HEADER, '');
        $customer = $token === '' ? null : $this->customers->findByToken($token);

        if ($customer !== null) {
            if (! $this->sources->allows($customer, $request->ip())) {
                Log::warning('Passerelle IA : jeton utilisé depuis une adresse non autorisée', [
                    'ai_customer_id' => $customer->id,
                    'ip' => $request->ip(),
                ]);

                return (new GatewayError('Ce jeton ne peut pas être utilisé depuis cette adresse.', 'source_not_allowed'))->toResponse();
            }

            $request->attributes->set('ai_customer', $customer);

            return $next($request);
        }

        $failuresKey = 'ai-gateway-auth:'.$request->ip();

        if (RateLimiter::tooManyAttempts($failuresKey, self::MAX_FAILURES_PER_MINUTE)) {
            return (new GatewayError('Trop de demandes en peu de temps. Réessayez dans un instant.', 'rate_limited'))
                ->toResponse(RateLimiter::availableIn($failuresKey));
        }

        RateLimiter::hit($failuresKey, 60);

        return (new GatewayError('Jeton d’API absent ou invalide.', 'unauthenticated'))->toResponse();
    }
}
