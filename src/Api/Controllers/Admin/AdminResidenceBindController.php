<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\User\User;
use Hooey\Residences\Audit;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Hooey\Residences\ResidenceService;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin bind / unbind of a certified user for one residence.
 *
 * Bind enforces the per-house cap unless the admin explicitly sends
 * override_cap=true, accepts role owner|family|tenant, and grants the
 * resolved resident group (setting, else group named 认证住户).
 *
 * Unbind removes ONLY the membership. Redemption history is kept and
 * used_count is NOT decremented: a consumed invite never becomes
 * reusable again. The resident group is removed once the user holds
 * no active membership.
 */
class AdminResidenceBindController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected ResidenceService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);

        $params = $request->getAttribute('routeParameters');
        $residenceId = (int) Arr::get($params, 'id');
        $method = strtoupper($request->getMethod());
        $residence = Residence::find($residenceId);

        if (! $residence) {
            return $this->error('房屋不存在。', 404);
        }

        if ($method === 'POST') {
            return $this->bind($request, $residence, (int) $actor->id);
        }
        if ($method === 'DELETE') {
            return $this->unbind($residence, (int) Arr::get($params, 'userId'), (int) $actor->id);
        }

        return $this->error('Unsupported method.', 405);
    }

    private function bind(ServerRequestInterface $request, Residence $residence, int $actorId): ResponseInterface
    {
        $input = $this->body($request);
        $userId = (int) ($input['user_id'] ?? 0);
        $user = $userId > 0 ? User::find($userId) : null;
        $role = (string) ($input['role'] ?? 'owner');
        $overrideCap = ! empty($input['override_cap']);

        if (! $user) {
            return $this->error('用户不存在。');
        }
        if (! in_array($role, ResidenceMembership::ROLES, true)) {
            return $this->error('角色无效（owner/family/tenant）。');
        }

        try {
            $membership = DB::transaction(function () use ($user, $residence, $role, $actorId, $overrideCap) {
                $m = $this->service->grantMembership(
                    (int) $user->id, (int) $residence->id, $role, $actorId, $overrideCap
                );
                $this->service->syncResidentGroup($user);
                Audit::log($actorId, 'bind', (int) $user->id, (int) $residence->id,
                    null, ['role' => $role, 'override_cap' => $overrideCap]);

                return $m;
            });
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        return new JsonResponse(['data' => [
            'residence_id' => (int) $residence->id,
            'user_id' => (int) $user->id,
            'username' => $user->username,
            'role' => $membership->role,
            'status' => $membership->status,
        ]], 201);
    }

    private function unbind(Residence $residence, int $userId, int $actorId): ResponseInterface
    {
        $kept = InviteRedemption::where('user_id', $userId)
            ->where('residence_id', $residence->id)->count();

        $removed = DB::transaction(function () use ($residence, $userId, $actorId, $kept) {
            $removed = $this->service->removeMembership($userId, (int) $residence->id);
            $user = User::find($userId);
            if ($user) {
                $this->service->syncResidentGroup($user);
            }
            Audit::log($actorId, 'unbind', $userId, (int) $residence->id,
                null, ['removed' => $removed, 'redemptions_kept' => $kept]);

            return $removed;
        });

        return new JsonResponse(['data' => [
            'removed' => $removed,
            'redemptions_kept' => $kept,
        ]]);
    }
}
