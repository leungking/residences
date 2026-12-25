<?php

namespace Hooey\Residences;

use Flarum\User\Throttler\LoginThrottler;
use Flarum\User\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Rate limiting for the house-number / nickname login resolvers.
 *
 * Layers keyed on canonical identities, so respelling the same
 * house or nickname cannot reset the counters:
 *  1. per IP + canonical account/house: 10 attempts/minute;
 *  2. per canonical account/house across all IPs: 30 attempts/minute
 *     (rotating source addresses, e.g. IPv6 privacy addresses,
 *     cannot spray one house without limit);
 *  3. per IP across both resolvers: 60 attempts/minute (spraying many
 *     houses/nicknames from one address still hits a ceiling);
 *  4. core LoginThrottler counters, shared with the normal token
 *     login: failures here are recorded under the same
 *     'login-attempts:' / 'login-attempts-ip:' keys core uses, and an
 *     account/IP already over core's limits is refused here too.
 *
 * Cache failures fail CLOSED (attempt treated as throttled): the
 * email/username core login remains available, so a cache outage
 * degrades the convenience resolvers instead of opening them up.
 */
class LoginThrottle
{
    public const PER_ACCOUNT_PER_MINUTE = 10;
    public const PER_ACCOUNT_GLOBAL_PER_MINUTE = 30;
    public const PER_IP_PER_MINUTE = 60;

    // Both dependencies are required constructor arguments: with
    // nullable defaults the container passes null for the unbound
    // RateLimiter instead of constructing it.
    public function __construct(
        protected CacheRepository $cache,
        protected RateLimiter $limiter
    ) {
    }

    public function ip(ServerRequestInterface $request): string
    {
        $ip = $request->getAttribute('ipAddress')
            ?? ($request->getServerParams()['REMOTE_ADDR'] ?? null);

        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
    }

    /**
     * Count one attempt against the canonical key. Returns true when
     * the attempt must be refused (limit reached or cache failure).
     */
    public function attempt(ServerRequestInterface $request, string $scope, string $canonicalKey): bool
    {
        try {
            $ip = $this->ip($request);
            $minute = date('YmdHi');

            $accountKey = 'hooey-residences:login:'.$scope.':'
                .hash('sha256', $ip.'|'.$canonicalKey).':'.$minute;
            $globalKey = 'hooey-residences:login:global:'.$scope.':'
                .hash('sha256', $canonicalKey).':'.$minute;
            $ipKey = 'hooey-residences:login:ip:'
                .hash('sha256', $ip).':'.$minute;

            $this->cache->add($accountKey, 0, 70);
            $this->cache->add($globalKey, 0, 70);
            $this->cache->add($ipKey, 0, 70);

            if ((int) $this->cache->increment($accountKey) > self::PER_ACCOUNT_PER_MINUTE
                || (int) $this->cache->increment($globalKey) > self::PER_ACCOUNT_GLOBAL_PER_MINUTE
                || (int) $this->cache->increment($ipKey) > self::PER_IP_PER_MINUTE) {
                return true;
            }

            // Core per-IP failure ceiling (30 failures / 10 minutes).
            if ($this->limiter->tooManyAttempts($this->coreIpKey($ip), LoginThrottler::$maxAttemptsPerIp)) {
                return true;
            }

            return false;
        } catch (\Throwable $e) {
            return true;
        }
    }

    /** True when core's per-account failure limit already blocks $user. */
    public function accountThrottled(ServerRequestInterface $request, User $user): bool
    {
        try {
            return $this->limiter->tooManyAttempts(
                $this->coreAccountKey($this->ip($request), $user),
                LoginThrottler::$maxAttempts
            );
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * Record a failed attempt in core's counters so resolver failures
     * and core token-login failures share one budget. $user is the
     * resolved account when exactly one was identified; otherwise only
     * the per-IP counter is hit (a house with several members must not
     * lock the whole family for one member's typos).
     */
    public function recordFailure(ServerRequestInterface $request, ?User $user): void
    {
        try {
            $ip = $this->ip($request);

            if ($user !== null) {
                $this->limiter->hit($this->coreAccountKey($ip, $user), LoginThrottler::$decaySeconds);
            }

            $this->limiter->hit($this->coreIpKey($ip), LoginThrottler::$ipDecaySeconds);
        } catch (\Throwable $e) {
            // The per-minute cache counters above still applied.
        }
    }

    /** Same key shape as Flarum\User\Throttler\LoginThrottler::keys(). */
    private function coreAccountKey(string $ip, User $user): string
    {
        return 'login-attempts:'.sha1($ip.'|'.mb_strtolower(trim((string) $user->username)));
    }

    private function coreIpKey(string $ip): string
    {
        return 'login-attempts-ip:'.sha1($ip);
    }
}
