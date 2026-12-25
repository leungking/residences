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
 * houses. Cache failures fail closed (429), like the login resolvers.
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

        $query = Residence::query();

        // Parse combinations like x栋x单元xxxx / x栋 3单元 / 三单元 /
        // x栋 / xxxx into building + unit + room conditions. Unit
        // accepts Chinese or Arabic numerals; results stay in natural
        // building -> unit -> room order below.
        $rest = str_replace([' ', '　'], '', $q);
        // Drop an optional community-name prefix (keep a leading unit).
        $rest = preg_replace('/^(?:(?![一二三四五六七八九十]单元)[^\d])+/u', '', $rest);
        $building = $unit = $room = null;
        if (preg_match('/(\d+)栋/u', $rest, $m)) {
            $building = $m[1].'栋';
            $rest = str_replace($m[0], '', $rest);
        }
        if (preg_match('/([一二三四五六七八九十]|\d+)单元/u', $rest, $m)) {
            $cn = ['1' => '一', '2' => '二', '3' => '三', '4' => '四', '5' => '五',
                '6' => '六', '7' => '七', '8' => '八', '9' => '九', '10' => '十'];
            $unit = ($cn[$m[1]] ?? $m[1]).'单元';
            $rest = str_replace($m[0], '', $rest);
        }
        if (preg_match('/(\d{3,4})号?/u', $rest, $m)) {
            $room = $m[1];
            $rest = str_replace($m[0], '', $rest);
        }

        if ($building !== null || $unit !== null || $room !== null) {
            if ($building !== null) {
                $query->where('building', $building);
            }
            if ($unit !== null) {
                $query->where('unit', $unit);
            }
            if ($room !== null) {
                $query->where('room_no', 'like', $room.'%');
            }
            $rest = trim($rest, '栋单元号');
            if ($rest !== '') {
                $restLike = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $rest).'%';
                $query->where(function ($w) use ($restLike) {
                    $w->where('community', 'like', $restLike)
                        ->orWhere('building', 'like', $restLike)
                        ->orWhere('unit', 'like', $restLike)
                        ->orWhere('room_no', 'like', $restLike);
                });
            }
        } else {
            $query->where(function ($w) use ($like) {
                $w->where('community', 'like', $like)
                    ->orWhere('building', 'like', $like)
                    ->orWhere('unit', 'like', $like)
                    ->orWhere('room_no', 'like', $like);
            });
        }

        $rows = $query
            ->orderBy('community')
            ->orderByRaw('CAST(building AS UNSIGNED)')
            ->orderByRaw("FIELD(unit, '一单元','二单元','三单元','四单元','五单元','六单元','七单元','八单元','九单元','十单元')")
            ->orderByRaw('CAST(room_no AS UNSIGNED)')
            ->limit(20)
            ->get(['id', 'community', 'building', 'unit', 'room_no']);

        return new JsonResponse([
            'data' => $rows->map(fn (Residence $r) => $r->toApiArray())->all(),
        ]);
    }

    private function throttled(ServerRequestInterface $request): bool
    {
        if ($this->cache === null) {
            return true; // fail closed, like the login resolvers
        }

        try {
            $ip = (string) ($request->getAttribute('ipAddress')
                ?? ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $key = 'hooey-residences:search:'.hash('sha256', $ip).':'.date('YmdHi');

            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return true; // fail closed
        }
    }
}
