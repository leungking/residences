<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Hooey\Residences\InviteCode;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin invite-code list with type/status filters and per-type stats.
 * Status precedence: revoked > used > expired > unused.
 */
class AdminInvitesController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        $query = $request->getQueryParams();
        $type = (string) ($query['type'] ?? '');
        $status = (string) ($query['status'] ?? '');
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($query['per_page'] ?? 50)));

        $all = InviteCode::orderBy('id', 'desc')->get();

        $stats = ['total' => ['unused' => 0, 'used' => 0, 'expired' => 0, 'revoked' => 0]];

        foreach (InviteCode::TYPES as $t) {
            $stats[$t] = ['unused' => 0, 'used' => 0, 'expired' => 0, 'revoked' => 0];
        }

        $filtered = [];

        foreach ($all as $code) {
            $s = $code->status();
            $stats[$code->type][$s]++;
            $stats['total'][$s]++;

            if ($type !== '' && $code->type !== $type) {
                continue;
            }

            if ($status !== '' && $s !== $status) {
                continue;
            }

            $filtered[] = $code;
        }

        $total = count($filtered);
        $pageRows = array_slice($filtered, ($page - 1) * $perPage, $perPage);

        $data = [];

        foreach ($pageRows as $code) {
            $data[] = $this->serialize($code);
        }

        return new JsonResponse([
            'data' => $data,
            'meta' => ['stats' => $stats, 'total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    private function serialize(InviteCode $code): array
    {
        return [
            'id' => $code->id,
            'code' => $code->code,
            'type' => $code->type,
            'max_uses' => $code->max_uses,
            'used_count' => $code->used_count,
            'expires_at' => $code->expires_at ? $code->expires_at->toDateTimeString() : null,
            'revoked_at' => $code->revoked_at ? $code->revoked_at->toDateTimeString() : null,
            'status' => $code->status(),
            'created_at' => $code->created_at ? $code->created_at->toDateTimeString() : null,
        ];
    }
}
