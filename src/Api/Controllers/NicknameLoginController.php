<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\User\User;
use Hooey\Residences\ActiveUser;
use Hooey\Residences\LoginThrottle;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Nickname login resolver. Usernames are random backend identifiers
 * (admin excepted); residents register and log in with their unique
 * nickname. Checks the password against the account with that
 * nickname and, only on a correct password, returns its username so
 * the frontend completes the normal core login. Unknown nickname and
 * wrong password get the same generic 401.
 *
 * Throttling (LoginThrottle) keys on the resolved account id when
 * the nickname exists, so case/spacing respellings share one
 * counter, plus a per-IP total across both login resolvers;
 * failures are recorded in core LoginThrottler's counters.
 * Email/username login stays as core fallback.
 */
class NicknameLoginController implements RequestHandlerInterface
{
    public function __construct(protected LoginThrottle $throttle)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody() ?: [];
        $nickname = trim((string) ($body['nickname'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        $user = $nickname !== ''
            ? User::query()->where('nickname', $nickname)->first()
            : null;

        $canonical = $user !== null
            ? 'user:'.(int) $user->id
            : 'nick:'.mb_strtolower($nickname);

        if ($this->throttle->attempt($request, 'nickname', $canonical)) {
            return $this->fail(429);
        }

        if ($user !== null && $this->throttle->accountThrottled($request, $user)) {
            return $this->fail(429);
        }

        if ($user !== null && $password !== '' && $user->checkPassword($password)) {
            return new JsonResponse(['data' => [
                'username' => $user->username,
                'display_name' => ActiveUser::displayName($user),
            ]]);
        }

        $this->throttle->recordFailure($request, $user);

        return $this->fail(401);
    }

    private function fail(int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => '昵称或密码不正确。']]], $status);
    }
}
