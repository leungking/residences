<?php

namespace Hooey\Residences\Api\Controllers;

use Hooey\Residences\ActiveUser;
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
 * active members' building/unit/room + nickname, in natural
 * building -> unit -> room order; members without a nickname
 * appear as 新邻居, never as their random backend username, and
 * usernames/emails/house details are never returned.
 *
 * POST only, so the room number stays out of URLs and access logs.
 * Exact room number required and throttled per IP to slow
 * enumeration; cache failures fail closed (429).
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
        $input = trim((string) ($body['identification'] ?? ''));

        $addr = HouseAddress::parse($input);
        $isBareRoom = $addr === null && preg_match('/^\d{3,5}$/', $input);

        if ($addr === null && ! $isBareRoom) {
            return new JsonResponse(['data' => []]);
        }

        // Short server cache: candidates change only when a member
        // certifies or renames, so 30s staleness is invisible and
        // repeat lookups skip the database entirely. The key is the
        // canonical house/room, so respellings share one entry; the
        // v2 prefix drops entries cached before the 新邻居 fix.
        $canonical = $addr !== null
            ? $addr['building'].'|'.$addr['unit'].'|'.(int) $addr['room_no']
            : 'room:'.(int) $input;
        $cacheKey = 'hooey-residences:house-candidates:v2:'.hash('sha256', $canonical);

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
        if ($addr !== null) {
            $query->where('building', $addr['building'])
                ->where('unit', $addr['unit'])
                ->where('room_no', $addr['room_no']);
        } else {
            $query->where('room_no', $input);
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
            ->with('user')
            ->limit(60)
            ->get();

        $byHouse = $memberships->groupBy('residence_id');
        $data = [];
        foreach ($houses as $house) {
            foreach ($byHouse->get($house->id, []) as $membership) {
                $user = $membership->user;
                // Only accounts that can actually log in are offered
                // as candidates (email confirmed, not suspended).
                if (! $user || ! ActiveUser::isActive($user)) {
                    continue;
                }
                $data[] = [
                    'building' => $house->building,
                    'unit' => $house->unit,
                    'room_no' => $house->room_no,
                    'nickname' => ActiveUser::displayName($user),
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
            return true;
        }
        try {
            $ip = $request->getAttribute('ipAddress')
                ?? ($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown');
            $key = 'hooey-residences:house-candidates:'.hash('sha256', (string) $ip).':'.date('YmdHi');
            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return true;
        }
    }
}
