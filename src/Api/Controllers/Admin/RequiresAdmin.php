<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Psr\Http\Message\ServerRequestInterface;

trait RequiresAdmin
{
    protected function assertAdmin(ServerRequestInterface $request): void
    {
        $actor = RequestUtil::getActor($request);

        if ($actor->isGuest() || ! $actor->isAdmin()) {
            throw new PermissionDeniedException();
        }
    }

    protected function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();

        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    protected function likeEscape(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
