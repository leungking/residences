<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\User\User;
use Hooey\Residences\Audit;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Hooey\Residences\ResidenceService;
use Illuminate\Database\Capsule\Manager as DB;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Admin house-number correction: move a user's membership from the
 * wrong house to the right one in one transaction (typos at
 * registration, community-supervision reports). Role can be set at
 * the same time; the per-house cap applies unless override_cap.
 * Redemption history is kept untouched.
 */
class AdminMembershipMoveController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected ResidenceService $service)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);
        $input = $this->body($request);
        $userId = (int) ($input['user_id'] ?? 0);
        $fromId = (int) ($input['from_residence_id'] ?? 0);
        $toId = (int) ($input['to_residence_id'] ?? 0);
        $role = (string) ($input['role'] ?? '');
        $overrideCap = ! empty($input['override_cap']);

        $user = $userId > 0 ? User::find($userId) : null;
        $from = $fromId > 0 ? Residence::find($fromId) : null;
        $to = $toId > 0 ? Residence::find($toId) : null;
        if (! $user || ! $from || ! $to) {
            return $this->error('用户或房屋不存在。');
        }
        if ($fromId === $toId && $role === '') {
            return $this->error('新旧房屋相同。');
        }
        $existing = ResidenceMembership::where('user_id', $userId)
            ->where('residence_id', $fromId)->first();
        if (! $existing) {
            return $this->error('该用户不在原房屋名下。');
        }
        if ($role === '') {
            $role = $existing->role;
        }
        if (! in_array($role, ResidenceMembership::ROLES, true)) {
            return $this->error('角色无效（owner/family/tenant）。');
        }

        try {
            DB::transaction(function () use ($user, $from, $to, $role, $actor, $overrideCap) {
                if ((int) $from->id !== (int) $to->id) {
                    // Grant first (cap-checked); only then drop the
                    // old membership, so a cap failure changes nothing.
                    $this->service->grantMembership(
                        (int) $user->id, (int) $to->id, $role, (int) $actor->id, $overrideCap
                    );
                    $this->service->removeMembership((int) $user->id, (int) $from->id);
                } else {
                    $this->service->grantMembership(
                        (int) $user->id, (int) $to->id, $role, (int) $actor->id, true
                    );
                }
                $this->service->syncResidentGroup($user);
                Audit::log((int) $actor->id, 'membership_move', (int) $user->id,
                    (int) $to->id, null, [
                        'from_residence_id' => (int) $from->id,
                        'role' => $role,
                        'override_cap' => $overrideCap,
                    ]);
            });
        } catch (\DomainException $e) {
            return $this->error($e->getMessage());
        }

        return new JsonResponse(['data' => [
            'user_id' => (int) $user->id,
            'username' => $user->username,
            'from_residence_id' => (int) $from->id,
            'to_residence_id' => (int) $to->id,
            'role' => $role,
        ]]);
    }
}
