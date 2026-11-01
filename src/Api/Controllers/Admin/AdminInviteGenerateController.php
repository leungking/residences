<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Carbon\Carbon;
use Hooey\Residences\InviteCode;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin invite-code generation (same code format as the console command:
 * 12 uppercase alphanumerics, unique-checked).
 */
class AdminInviteGenerateController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        $input = $this->body($request);
        $type = (string) ($input['type'] ?? '');
        $count = (int) ($input['count'] ?? 0);
        $maxUses = (int) ($input['max_uses'] ?? 1);
        $expiresDays = $input['expires_days'] ?? null;

        if (! in_array($type, InviteCode::TYPES, true)) {
            return new JsonResponse(['errors' => [['detail' => '邀请码类型无效。']]], 422);
        }

        if ($count < 1 || $count > 100) {
            return new JsonResponse(['errors' => [['detail' => '生成数量须在 1-100 之间。']]], 422);
        }

        if ($maxUses < 1) {
            return new JsonResponse(['errors' => [['detail' => '可用次数须大于 0。']]], 422);
        }

        $expiresAt = null;

        if ($expiresDays !== null && $expiresDays !== '') {
            if (! is_numeric($expiresDays) || (int) $expiresDays < 1) {
                return new JsonResponse(['errors' => [['detail' => '有效天数须为正整数。']]], 422);
            }

            $expiresAt = Carbon::now()->addDays((int) $expiresDays);
        }

        $created = [];

        for ($i = 0; $i < $count; $i++) {
            do {
                $code = strtoupper(Str::random(12));
            } while (InviteCode::where('code', $code)->exists());

            $created[] = InviteCode::create([
                'code' => $code,
                'type' => $type,
                'max_uses' => $maxUses,
                'used_count' => 0,
                'expires_at' => $expiresAt,
            ]);
        }

        $data = [];

        foreach ($created as $code) {
            $data[] = [
                'id' => $code->id,
                'code' => $code->code,
                'type' => $code->type,
                'max_uses' => $code->max_uses,
                'used_count' => 0,
                'expires_at' => $expiresAt ? $expiresAt->toDateTimeString() : null,
                'status' => 'unused',
            ];
        }

        return new JsonResponse(['data' => $data], 201);
    }
}
