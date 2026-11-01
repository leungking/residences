<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Carbon\Carbon;
use Hooey\Residences\InviteCode;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Revoke an invite code. Only unused codes can be revoked.
 */
class AdminInviteRevokeController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        $id = (int) Arr::get($request->getAttribute('routeParameters'), 'id');
        $code = InviteCode::find($id);

        if (! $code) {
            return new JsonResponse(['errors' => [['detail' => '邀请码不存在。']]], 404);
        }

        if ($code->status() !== 'unused') {
            return new JsonResponse(['errors' => [['detail' => '只有未用的码可以作废。']]], 422);
        }

        $code->revoked_at = Carbon::now();
        $code->save();

        return new JsonResponse(['data' => ['id' => $code->id, 'status' => 'revoked']]);
    }
}
