<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Carbon\Carbon;
use Flarum\User\User;
use Hooey\Residences\Api\Controllers\ResidenceCorrectionsController;
use Hooey\Residences\Audit;
use Hooey\Residences\ResidenceCorrection;
use Hooey\Residences\ResidenceService;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin review of 认证纠错 requests:
 *   GET  /hooey/admin/residence-corrections?status=pending
 *   POST /hooey/admin/residence-corrections/{id}/approve  {override_cap?, role?}
 *   POST /hooey/admin/residence-corrections/{id}/reject   {review_note?}
 * Approve moves the membership transactionally (removes the stated
 * current house, adds the requested one, respects the cap unless the
 * admin overrides) and syncs the resident group.
 */
class AdminResidenceCorrectionsController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected ResidenceService $service)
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
            $action = (string) Arr::get($params, 'action');

            return $action === 'approve'
                ? $this->approve($request, (int) $id, (int) $actor->id)
                : $this->reject($request, (int) $id, (int) $actor->id);
        }

        return $this->error('Unsupported method.', 405);
    }

    private function index(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $status = (string) ($query['status'] ?? '');
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($query['per_page'] ?? 50)));

        $builder = ResidenceCorrection::with(['user', 'currentResidence', 'requestedResidence'])
            ->orderBy('id', 'desc');
        if (in_array($status, ResidenceCorrection::STATUSES, true)) {
            $builder->where('status', $status);
        }

        $total = (clone $builder)->count();
        $rows = $builder->offset(($page - 1) * $perPage)->limit($perPage)->get();

        return new JsonResponse([
            'data' => $rows->map(
                fn (ResidenceCorrection $c) => ResidenceCorrectionsController::serialize($c)
            )->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    private function approve(ServerRequestInterface $request, int $id, int $actorId): ResponseInterface
    {
        $input = $this->body($request);
        $overrideCap = ! empty($input['override_cap']);
        $role = (string) ($input['role'] ?? 'owner');
        $note = trim((string) ($input['review_note'] ?? ''));

        try {
            $correction = DB::transaction(function () use ($id, $actorId, $overrideCap, $role, $note) {
                $correction = ResidenceCorrection::where('id', $id)
                    ->lockForUpdate()->first();

                if (! $correction) {
                    throw new \DomainException('纠错申请不存在。');
                }
                if ($correction->status !== 'pending') {
                    throw new \DomainException('该申请已处理，不能重复审核。');
                }

                $user = User::findOrFail($correction->user_id);

                if ($correction->current_residence_id) {
                    $this->service->removeMembership(
                        (int) $user->id, (int) $correction->current_residence_id
                    );
                }

                // Throws at the cap unless the admin overrode it;
                // the whole move (incl. removal above) rolls back.
                $this->service->grantMembership(
                    (int) $user->id,
                    (int) $correction->requested_residence_id,
                    $role,
                    $actorId,
                    $overrideCap
                );

                $this->service->syncResidentGroup($user);

                $correction->fill([
                    'status' => 'approved',
                    'reviewed_by' => $actorId,
                    'reviewed_at' => Carbon::now(),
                    'review_note' => $note !== '' ? $note : null,
                ])->save();

                Audit::log($actorId, 'correction_approve', (int) $user->id,
                    (int) $correction->requested_residence_id, null, [
                        'correction_id' => (int) $correction->id,
                        'current_residence_id' => $correction->current_residence_id,
                        'override_cap' => $overrideCap,
                    ]);

                return $correction;
            });
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        $correction->load(['user', 'currentResidence', 'requestedResidence']);

        return new JsonResponse([
            'data' => ResidenceCorrectionsController::serialize($correction),
        ]);
    }

    private function reject(ServerRequestInterface $request, int $id, int $actorId): ResponseInterface
    {
        $note = trim((string) ($this->body($request)['review_note'] ?? ''));

        try {
            $correction = DB::transaction(function () use ($id, $actorId, $note) {
                $correction = ResidenceCorrection::where('id', $id)
                    ->lockForUpdate()->first();

                if (! $correction) {
                    throw new \DomainException('纠错申请不存在。');
                }
                if ($correction->status !== 'pending') {
                    throw new \DomainException('该申请已处理，不能重复审核。');
                }

                $correction->fill([
                    'status' => 'rejected',
                    'reviewed_by' => $actorId,
                    'reviewed_at' => Carbon::now(),
                    'review_note' => $note !== '' ? $note : null,
                ])->save();

                Audit::log($actorId, 'correction_reject', (int) $correction->user_id,
                    (int) $correction->requested_residence_id, null,
                    ['correction_id' => (int) $correction->id]);

                return $correction;
            });
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        $correction->load(['user', 'currentResidence', 'requestedResidence']);

        return new JsonResponse([
            'data' => ResidenceCorrectionsController::serialize($correction),
        ]);
    }
}
