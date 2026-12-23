<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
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
 * wrong password get the same generic 401. Throttled per IP +
 * nickname. Email/username login stays as core fallback.
 */
class NicknameLoginController implements RequestHandlerInterface
{
    private const LIMIT_PER_MINUTE = 10;

    public function __construct(protected ?CacheRepository $cache = null)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody() ?: [];
        $nickname = trim((string) ($body['nickname'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($this->throttled($request, $nickname)) {
            return $this->fail(429);
        }
        if ($nickname === '' || $password === '') {
            return $this->fail(401);
        }

        $user = User::query()->where('nickname', $nickname)->first();
        if ($user && $user->checkPassword($password)) {
            return new JsonResponse(['data' => [
                'username' => $user->username,
                'display_name' => $user->display_name,
            ]]);
        }

        return $this->fail(401);
    }

    private function fail(int $status): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => '昵称或密码不正确。']]], $status);
    }

    private function throttled(ServerRequestInterface $request, string $nickname): bool
    {
        if ($this->cache === null) {
            return false;
        }
        try {
            $ip = (string) (($request->getServerParams()['REMOTE_ADDR'] ?? 'unknown'));
            $key = 'hooey-residences:nickname-login:'.hash('sha256', $ip.'|'.$nickname).':'.date('YmdHi');
            $this->cache->add($key, 0, 70);

            return (int) $this->cache->increment($key) > self::LIMIT_PER_MINUTE;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
