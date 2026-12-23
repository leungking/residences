<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\User\User;
use Hooey\Residences\HouseAddress;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * House-number login resolver. Checks the password against the
 * active members of that house and, only on a correct password,
 * returns that one account's username so the frontend completes
 * the normal core login. Wrong house/password/no members all get
 * the same generic 401; no account list is exposed. Throttled
 * per IP + house. Username/email login is untouched.
 */
class HouseLoginController implements RequestHandlerInterface
{
    private const LIMIT_PER_MINUTE = 10;

    public function __construct(protected ?CacheRepository $cache = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody() ?: [];
        $identification = trim((string) ($body['identification'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        // Candidate pick (2026-12-23): the member chosen from the
        // room-number candidate list; password is then checked
        // only against members with that nickname.
        $nickname = trim((string) ($body['nickname'] ?? ''));

        if ($this->throttled($request, $identification)) {
            return $this->fail(429);
        }
        $addr = HouseAddress::parse($identification);
        if ($addr === null || $password === '') {
            return $this->fail(401);
        }
        $house = Residence::query()
            ->where('building', $addr['building'])
            ->where('unit', $addr['unit'])
            ->where('room_no', $addr['room_no'])
            ->first();
        if (! $house) {
            return $this->fail(401);
        }
        $userIds = ResidenceMembership::query()->active()
            ->where('residence_id', $house->id)
            ->limit(8)
            ->pluck('user_id');

        foreach (User::query()->whereIn('id', $userIds)->get() as $user) {
            if ($nickname !== '' && $user->display_name !== $nickname) {
                continue;
            }
            if ($user->checkPassword($password)) {
                return new JsonResponse(['data' => [
                    'username' => $user->username,
                    'display_name' => $user->display_name,
                ]]);
            }
        }

        return $this->fail(401);
    }

    private function fail(int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => '房屋号或密码不正确。']]], $status);
    }

    private function throttled(ServerRequestInterface $request, string $identification): bool
    {
        if ($this->cache === null) {
            return false;
        }
        try {
            $ip = (string) (($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $key = 'hooey-residences:house-login:'.hash('sha256', $ip.'|'.$identification).':'.date('YmdHi');
            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
