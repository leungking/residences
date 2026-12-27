<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Hooey\Residences\InviteCode;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin invite list. Codes are masked (hash at rest); each row shows
 * its assigned house, batch and creator. Status precedence:
 * revoked > used > expired > partial > unused.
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

        $all = InviteCode::with(['assignedResidence', 'creator'])
            ->orderBy('id', 'desc')->get();

        $blank = ['unused' => 0, 'partial' => 0, 'used' => 0, 'expired' => 0, 'revoked' => 0];
        $stats = ['total' => $blank];
        foreach (InviteCode::TYPES as $t) {
            $stats[$t] = $blank;
        }

        $filtered = [];
        foreach ($all as $code) {
            $s = $code->status();
            if (isset($stats[$code->type][$s])) {
                $stats[$code->type][$s]++;
            }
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
        $data = array_map(fn (InviteCode $c) => $this->serialize($c), $pageRows);

        return new JsonResponse([
            'data' => $data,
            'meta' => ['stats' => $stats, 'total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    private function serialize(InviteCode $code): array
    {
        return [
            'id' => (int) $code->id,
            'code' => $code->maskedCode(),
            'code_hint' => $code->maskedCode(),
            'type' => $code->type,
            'max_uses' => (int) $code->max_uses,
            'used_count' => (int) $code->used_count,
            'expires_at' => $code->expires_at ? $code->expires_at->toDateTimeString() : null,
            'revoked_at' => $code->revoked_at ? $code->revoked_at->toDateTimeString() : null,
            'status' => $code->status(),
            'created_at' => $code->created_at ? $code->created_at->toDateTimeString() : null,
            'assigned_residence' => $code->assignedResidence
                ? $code->assignedResidence->toApiArray() : null,
            'batch_label' => $code->batch_label,
            'access_days' => $code->access_days ? (int) $code->access_days : null,
            'created_by' => $code->creator
                ? ['id' => (int) $code->creator->id, 'username' => $code->creator->username]
                : null,
        ];
    }
}
