<?php

namespace Hooey\Residences\Api\Controllers;

use Hooey\Residences\Residence;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Guest-usable house search for the registration / correction forms.
 * Returns house fields only (never member info), requires at least 2
 * characters, at most 20 rows, and is throttled per IP via the Flarum
 * cache (30 requests/minute) to slow bulk enumeration of the 2,480
 * houses. Cache failures never break the search itself.
 */
class SearchResidencesController implements RequestHandlerInterface
{
    private const LIMIT_PER_MINUTE = 30;

    public function __construct(protected ?CacheRepository $cache = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->throttled($request)) {
            return new JsonResponse(
                ['errors' => [['detail' => '搜索太频繁，请稍后再试。']]], 429
            );
        }

        $params = $request->getQueryParams();
        $q = trim((string) ($params['q'] ?? ''));

        if (mb_strlen($q) < 2) {
            return new JsonResponse(['data' => []]);
        }

        $q = mb_substr($q, 0, 50);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $rows = Residence::query()
            ->where(function ($query) use ($like) {
                $query->where('community', 'like', $like)
                    ->orWhere('building', 'like', $like)
                    ->orWhere('unit', 'like', $like)
                    ->orWhere('room_no', 'like', $like);
            })
            ->orderBy('community')->orderBy('building')
            ->orderBy('unit')->orderBy('room_no')
            ->limit(20)
            ->get(['id', 'community', 'building', 'unit', 'room_no']);

        return new JsonResponse([
            'data' => $rows->map(fn (Residence $r) => $r->toApiArray())->all(),
        ]);
    }

    private function throttled(ServerRequestInterface $request): bool
    {
        if ($this->cache === null) {
            return false;
        }

        try {
            $server = $request->getServerParams();
            $ip = (string) ($server['REMOTE_ADDR'] ?? 'unknown');
            $key = 'hooey-residences:search:'.hash('sha256', $ip).':'.date('YmdHi');

            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
