<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\User\User;
use Hooey\Residences\ActiveUser;
use Hooey\Residences\HouseAddress;
use Hooey\Residences\LoginThrottle;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * House-number login resolver. Checks the password against the
 * active members of that house and, only on a correct password,
 * returns that one account's username so the frontend completes
 * the normal core login. Wrong house/password/no members all get
 * the same generic 401; no account list is exposed.
 *
 * Throttling (LoginThrottle) keys on the canonical house
 * (building|unit|room number as parsed, so x栋x单元xxxx, x-x-xxxx,
 * spaces and community prefixes share one counter) plus a per-IP
 * total across both login resolvers, and failures are recorded in
 * core LoginThrottler's counters. Username/email login is untouched.
 */
class HouseLoginController implements RequestHandlerInterface
{
    public function __construct(protected LoginThrottle $throttle)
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

        $addr = HouseAddress::parse($identification);
        $canonical = $addr !== null
            ? 'house:'.$addr['building'].'|'.$addr['unit'].'|'.(int) $addr['room_no']
            : 'invalid:'.hash('sha256', mb_strtolower(preg_replace('/\s+/u', '', $identification)));

        if ($this->throttle->attempt($request, 'house', $canonical)) {
            return $this->fail(429);
        }

        if ($addr === null || $password === '') {
            $this->throttle->recordFailure($request, null);

            return $this->fail(401);
        }

        $house = Residence::query()
            ->where('building', $addr['building'])
            ->where('unit', $addr['unit'])
            ->where('room_no', $addr['room_no'])
            ->first();

        if (! $house) {
            $this->throttle->recordFailure($request, null);

            return $this->fail(401);
        }

        $userIds = ResidenceMembership::query()->active()
            ->where('residence_id', $house->id)
            ->limit(8)
            ->pluck('user_id');

        $candidates = [];
        foreach (User::query()->whereIn('id', $userIds)->get() as $user) {
            if ($nickname !== '' && ! $this->nicknameMatches($user, $nickname)) {
                continue;
            }
            $candidates[] = $user;
        }

        // Accounts already over core's failure limit are skipped; if
        // every candidate is locked out the answer is 429, matching
        // what the core token login would do next anyway.
        $usable = array_values(array_filter(
            $candidates,
            fn (User $user) => ! $this->throttle->accountThrottled($request, $user)
        ));

        if ($candidates !== [] && $usable === []) {
            return $this->fail(429);
        }

        foreach ($usable as $user) {
            if ($user->checkPassword($password)) {
                return new JsonResponse(['data' => [
                    'username' => $user->username,
                    'display_name' => ActiveUser::displayName($user),
                ]]);
            }
        }

        $this->throttle->recordFailure(
            $request,
            count($candidates) === 1 ? $candidates[0] : null
        );

        return $this->fail(401);
    }

    private function nicknameMatches(User $user, string $nickname): bool
    {
        if (trim((string) ($user->getAttribute('nickname') ?? '')) === $nickname) {
            return true;
        }

        // Candidates without a nickname are shown as 新邻居; picking
        // that card must still resolve to the unnamed account.
        return $nickname === '新邻居'
            && trim((string) ($user->getAttribute('nickname') ?? '')) === '';
    }

    private function fail(int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => '房屋号或密码不正确。']]], $status);
    }
}
