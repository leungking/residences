<?php

namespace Hooey\Residences\Api\Controllers;

use Hooey\Residences\InviteCode;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Registration helper: given an invite code the neighbour already
 * holds, return its bound house so the form can pre-select it.
 * Invalid/expired/exhausted codes get one generic answer.
 * Throttled per IP against code guessing.
 */
class InviteLookupController implements RequestHandlerInterface
{
    private const LIMIT_PER_MINUTE = 20;

    public function __construct(protected ?CacheRepository $cache = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->throttled($request)) {
            return new JsonResponse(['data' => ['valid' => false]], 429);
        }
        $body = $request->getParsedBody() ?: [];
        $code = trim((string) ($body['invite_code'] ?? ''));
        if (mb_strlen($code) < 6 || mb_strlen($code) > 128) {
            return new JsonResponse(['data' => ['valid' => false]]);
        }
        $invite = InviteCode::findByPlaintext($code);
        if (! $invite || $invite->revoked_at !== null || $invite->isExpired() || $invite->isExhausted()) {
            return new JsonResponse(['data' => ['valid' => false]]);
        }
        // Only resident links carry a bound house to pre-select.
        $house = $invite->type === 'resident' && $invite->assigned_residence_id ? $invite->assignedResidence()->first() : null;

        return new JsonResponse(['data' => [
            'valid' => true,
            'requires_residence' => $invite->requiresResidence(),
            'type' => $invite->type,
            'residence' => $house ? $house->toApiArray() : null,
        ]]);
    }

    private function throttled(ServerRequestInterface $request): bool
    {
        if ($this->cache === null) {
            return true; // fail closed, like the login resolvers
        }
        try {
            $ip = (string) ($request->getAttribute('ipAddress') ?? ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $key = 'hooey-residences:invite-lookup:'.hash('sha256', $ip).':'.date('YmdHi');
            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return true; // fail closed
        }
    }
}
