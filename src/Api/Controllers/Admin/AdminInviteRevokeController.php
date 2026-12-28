<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Carbon\Carbon;
use Hooey\Residences\Audit;
use Hooey\Residences\InviteCode;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Revoke an invite code's remaining uses. Works for unused and
 * partially used codes; exhausted or already-revoked codes cannot be
 * revoked. Past redemptions are untouched.
 */
class AdminInviteRevokeController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);

        $id = (int) Arr::get($request->getAttribute('routeParameters'), 'id');
        $code = InviteCode::find($id);

        if (! $code) {
            return $this->error('邀请链接不存在。', 404);
        }
        if ($code->revoked_at !== null) {
            return $this->error('该邀请链接已作废。');
        }
        if ($code->isExhausted()) {
            return $this->error('该邀请链接已用完，无剩余次数可作废。');
        }

        $code->revoked_at = Carbon::now();
        $code->save();

        Audit::log((int) $actor->id, 'invite_revoke', null,
            $code->assigned_residence_id ? (int) $code->assigned_residence_id : null,
            (int) $code->id, ['used_count' => (int) $code->used_count]);

        return new JsonResponse(['data' => ['id' => (int) $code->id, 'status' => 'revoked']]);
    }
}
