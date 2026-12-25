<?php

namespace Hooey\Residences\Api\Controllers;

use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Hooey\Residences\ActiveUser;
use Hooey\Residences\Audit;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceCorrection;
use Hooey\Residences\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * 认证纠错 for logged-in users:
 *   POST /hooey/residence-corrections      submit a correction request
 *   GET  /hooey/my-residence-corrections   own requests + status
 */
class ResidenceCorrectionsController implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        if ($actor->isGuest()) {
            throw new PermissionDeniedException();
        }

        if (strtoupper($request->getMethod()) === 'POST') {
            // Writes require an active account (email confirmed, not
            // suspended); reading one's own requests stays available.
            if (! ActiveUser::isActive($actor)) {
                throw new PermissionDeniedException();
            }

            return $this->store($request, (int) $actor->id);
        }

        $rows = ResidenceCorrection::with(['currentResidence', 'requestedResidence'])
            ->where('user_id', $actor->id)
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get();

        return new JsonResponse([
            'data' => $rows->map(fn (ResidenceCorrection $c) => self::serialize($c))->all(),
        ]);
    }

    private function store(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        $input = $this->body($request);
        $requestedId = (int) ($input['requested_residence_id'] ?? 0);
        $currentId = isset($input['current_residence_id']) && (int) $input['current_residence_id'] > 0
            ? (int) $input['current_residence_id'] : null;
        $reason = trim((string) ($input['reason'] ?? ''));

        if ($requestedId <= 0 || ! Residence::where('id', $requestedId)->exists()) {
            return $this->error('请选择要纠正到的房屋。');
        }
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
            return $this->error('请填写纠错原因（5-1000 字）。');
        }
        if ($currentId !== null && ! ResidenceMembership::query()->active()
                ->where('user_id', $userId)
                ->where('residence_id', $currentId)->exists()) {
            return $this->error('当前房屋不是你已认证的房屋。');
        }
        if (ResidenceMembership::query()->active()
                ->where('user_id', $userId)->where('residence_id', $requestedId)->exists()) {
            return $this->error('你已经是该房屋的认证住户，无需纠错。');
        }
        if (ResidenceCorrection::where('user_id', $userId)
                ->where('requested_residence_id', $requestedId)
                ->where('status', 'pending')->exists()) {
            return $this->error('你已有一条指向该房屋的待审核纠错申请。');
        }

        $correction = ResidenceCorrection::create([
            'user_id' => $userId,
            'current_residence_id' => $currentId,
            'requested_residence_id' => $requestedId,
            'reason' => $reason,
            'status' => 'pending',
        ]);

        Audit::log($userId, 'correction_submit', $userId, $requestedId, null,
            ['correction_id' => (int) $correction->id, 'current_residence_id' => $currentId]);

        $correction->load(['currentResidence', 'requestedResidence']);

        return new JsonResponse(['data' => self::serialize($correction)], 201);
    }

    public static function serialize(ResidenceCorrection $c): array
    {
        return [
            'id' => (int) $c->id,
            'user_id' => (int) $c->user_id,
            'username' => $c->user ? $c->user->username : null,
            'current_residence' => $c->currentResidence
                ? $c->currentResidence->toApiArray() : null,
            'requested_residence' => $c->requestedResidence
                ? $c->requestedResidence->toApiArray() : null,
            'reason' => $c->reason,
            'status' => $c->status,
            'reviewed_by' => $c->reviewed_by ? (int) $c->reviewed_by : null,
            'reviewed_at' => $c->reviewed_at ? $c->reviewed_at->toDateTimeString() : null,
            'review_note' => $c->review_note,
            'created_at' => $c->created_at ? $c->created_at->toDateTimeString() : null,
        ];
    }

    private function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        $raw = (string) $request->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function error(string $detail, int $status = 422): JsonResponse
    {
        return new JsonResponse(['errors' => [['detail' => $detail]]], $status);
    }
}
