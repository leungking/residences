<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Hooey\Residences\HouseDispute;
use Hooey\Residences\HouseDisputeLogic;
use Hooey\Residences\HouseDisputeService;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin 房号异议 handling (backend 房号异议 tab):
 *   GET  /hooey/admin/house-disputes?status=pending
 *   POST /hooey/admin/house-disputes/{id}/reject  {review_note?} 驳回异议
 *   POST /hooey/admin/house-disputes/{id}/revoke  {review_note?} 撤销被举报认证
 * Records stay listed under every status filter. Review works even
 * when the feature switch is off, so pending disputes can be cleared.
 * For a real resident who merely filled the wrong house, the existing
 * admin 改房号 (membership move) remains the correction path.
 */
class AdminHouseDisputesController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected HouseDisputeService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);
        $params = $request->getAttribute('routeParameters');
        $id = Arr::get($params, 'id');
        $method = strtoupper($request->getMethod());

        if ($method === 'GET' && $id === null) {
            return $this->index($request);
        }
        if ($method === 'POST' && $id !== null) {
            return $this->review(
                $request, $actor, (int) $id, (string) Arr::get($params, 'action')
            );
        }

        return $this->error('Unsupported method.', 405);
    }

    private function index(ServerRequestInterface $request): ResponseInterface
    {
        if (! $this->service->tableExists()) {
            return new JsonResponse([
                'data' => [],
                'meta' => ['total' => 0, 'page' => 1, 'per_page' => 50, 'pending' => 0],
            ]);
        }

        $query = $request->getQueryParams();
        $status = (string) ($query['status'] ?? '');
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($query['per_page'] ?? 50)));

        $builder = HouseDispute::with(['reporter', 'reportedUser', 'reviewer'])
            ->orderBy('id', 'desc');
        if (in_array($status, HouseDisputeLogic::STATUSES, true)) {
            $builder->where('status', $status);
        }

        $total = (clone $builder)->count();
        $rows = $builder->offset(($page - 1) * $perPage)->limit($perPage)->get();

        return new JsonResponse([
            'data' => $rows->map(fn (HouseDispute $d) => $d->toApiArray(true))->all(),
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'pending' => HouseDispute::where('status', 'pending')->count(),
            ],
        ]);
    }

    private function review(ServerRequestInterface $request, $actor, int $id, string $action): ResponseInterface
    {
        $note = (string) ($this->body($request)['review_note'] ?? '');

        try {
            $result = $this->service->review($actor, $id, $action, $note);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        $dispute = $result['dispute'];
        $dispute->load(['reporter', 'reportedUser', 'reviewer']);

        return new JsonResponse(['data' => array_merge($dispute->toApiArray(true), [
            'closed_ids' => $result['closed_ids'],
            'membership_removed' => $result['membership_removed'],
        ])]);
    }
}
