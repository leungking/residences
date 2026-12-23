<?php

namespace Hooey\Residences\Api\Controllers;

use Hooey\Residences\HouseAddress;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Login candidates for a typed room number (user design
 * 2026-12-23): type the room number, pick your house + nickname
 * from the associated list, then enter the password. Accepts a
 * bare room number (xxxx) or a full house address. Returns only
 * active members' building/unit/room + display name (nickname),
 * in natural building -> unit -> room order; never usernames,
 * emails or house details. Exact room number required and
 * throttled per IP to slow enumeration.
 */
class HouseCandidatesController implements RequestHandlerInterface
{
    private const LIMIT_PER_MINUTE = 20;

    public function __construct(protected ?CacheRepository $cache = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->throttled($request)) {
            return new JsonResponse(
                ['errors' => [['detail' => '查询太频繁，请稍后再试。']]], 429
            );
        }

        $body = $request->getParsedBody() ?: [];
        $input = trim((string) ($body['identification'] ?? ($request->getQueryParams()['identification'] ?? '')));

        // Short server cache: candidates change only when a member
        // certifies or renames, so 30s staleness is invisible and
        // repeat lookups skip the database entirely.
        $cacheKey = 'hooey-residences:house-candidates:data:'.hash('sha256', $input);
        if ($this->cache !== null) {
            try {
                $cached = $this->cache->get($cacheKey);
                if (is_array($cached)) {
                    return new JsonResponse(['data' => $cached]);
                }
            } catch (\Throwable $e) {
            }
        }

        $query = Residence::query();
        $addr = HouseAddress::parse($input);
        if ($addr !== null) {
            $query->where('building', $addr['building'])
                ->where('unit', $addr['unit'])
                ->where('room_no', $addr['room_no']);
        } elseif (preg_match('/^\d{3,5}$/', $input)) {
            $query->where('room_no', $input);
        } else {
            return new JsonResponse(['data' => []]);
        }

        $houses = $query
            ->orderByRaw('CAST(building AS UNSIGNED)')
            ->orderByRaw("FIELD(unit, '一单元','二单元','三单元','四单元','五单元','六单元','七单元','八单元','九单元','十单元')")
            ->orderByRaw('CAST(room_no AS UNSIGNED)')
            ->limit(30)
            ->get(['id', 'building', 'unit', 'room_no']);

        if ($houses->isEmpty()) {
            $this->store($cacheKey, []);
            return new JsonResponse(['data' => []]);
        }

        $memberships = ResidenceMembership::query()->active()
            ->whereIn('residence_id', $houses->pluck('id'))
            ->with('user:id,username,nickname')
            ->limit(60)
            ->get();

        $byHouse = $memberships->groupBy('residence_id');
        $data = [];
        foreach ($houses as $house) {
            foreach ($byHouse->get($house->id, []) as $membership) {
                $user = $membership->user;
                if (! $user) {
                    continue;
                }
                $data[] = [
                    'building' => $house->building,
                    'unit' => $house->unit,
                    'room_no' => $house->room_no,
                    'nickname' => $user->display_name,
                ];
            }
        }

        $this->store($cacheKey, $data);
        return new JsonResponse(['data' => $data]);
    }

    private function store(string $key, array $data): void
    {
        if ($this->cache === null) {
            return;
        }
        try {
            $this->cache->put($key, $data, 30);
        } catch (\Throwable $e) {
        }
    }

    private function throttled(ServerRequestInterface $request): bool
    {
        if ($this->cache === null) {
            return false;
        }
        try {
            $ip = (string) (($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $key = 'hooey-residences:house-candidates:'.hash('sha256', $ip).':'.date('YmdHi');
            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
