<?php

namespace App\Mcp\Portfolio\Http;

use App\Mcp\Portfolio\Contract;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only with this app's PORTFOLIO_MCP_TOKEN. The
 * answer never says whether the token was missing or wrong, or the server
 * has none. Failed attempts have their own limit, counted after the token
 * check, so a stranger can't use up the real caller's.
 */
final class AuthenticatePortfolio
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // GET and DELETE answer 405 whoever asks.
        if (! $request->isMethod('POST')) {
            return $next($request);
        }

        $valid = $this->isValid($request->headers->get('Authorization'));
        [$key, $limit] = $valid
            ? ['portfolio-mcp:requests', Contract::limit('requests_per_minute')]
            : ['portfolio-mcp:failed:'.sha1((string) $request->ip()), Contract::limit('failed_auth_per_minute_per_ip')];

        $limiter = $this->limiter();

        if ($limiter->tooManyAttempts($key, $limit)) {
            return response()->json(['message' => 'Too many requests.'], 429, ['Retry-After' => max(1, $limiter->availableIn($key))]);
        }

        $limiter->hit($key, 60);

        return $valid ? $next($request) : response()->json(['message' => 'Unauthorized.'], 401, ['WWW-Authenticate' => 'Bearer']);
    }

    private function isValid(?string $header): bool
    {
        $expected = trim((string) config('portfolio.token'));

        if (strlen($expected) < Contract::limit('min_token_length')) {
            return false;
        }

        return preg_match('/^Bearer +(\S+) *$/iD', (string) $header, $match) === 1
            && hash_equals(hash('sha256', $expected), hash('sha256', $match[1]));
    }

    private function limiter(): RateLimiter
    {
        $default = config('cache.default');
        $store = config('portfolio.rate_limit_store')
            ?? (config("cache.stores.{$default}.driver") === 'database' ? 'file' : $default);

        return new RateLimiter(Cache::store($store));
    }
}
