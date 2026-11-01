<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Hooey\Residences\InviteCode;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Bind / unbind a certified user for one residence (admin-only).
 *
 * Binding only creates the membership (admin assignment, no invite
 * consumption, so no redemption record and no cert source on /my-houses).
 * It also grants the certified-resident group: certification is what
 * earns the group, so an admin-certified user must hold it just like an
 * invite-certified one (same settings mapping as registration).
 * Unbinding removes the group again once the user holds no residence
 * membership at all; other groups are never touched here.
 * Unbinding fully reverses an invite certification: it removes the
 * membership, the matching redemption rows, and decrements the affected
 * codes' used_count (floored at 0) so the code becomes usable again.
 */
class AdminResidenceBindController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdmin($request);

        $params = $request->getAttribute('routeParameters');
        $residenceId = (int) Arr::get($params, 'id');
        $method = strtoupper($request->getMethod());

        $residence = Residence::find($residenceId);

        if (! $residence) {
            return new JsonResponse(['errors' => [['detail' => '房屋不存在。']]], 404);
        }

        if ($method === 'POST') {
            return $this->bind($request, $residence);
        }

        if ($method === 'DELETE') {
            return $this->unbind($residence, (int) Arr::get($params, 'userId'));
        }

        return new JsonResponse(['errors' => [['detail' => 'Unsupported method.']]], 405);
    }

    private function bind(ServerRequestInterface $request, Residence $residence): ResponseInterface
    {
        $userId = (int) ($this->body($request)['user_id'] ?? 0);
        $user = $userId > 0 ? User::find($userId) : null;

        if (! $user) {
            return new JsonResponse(['errors' => [['detail' => '用户不存在。']]], 422);
        }

        ResidenceMembership::firstOrCreate([
            'user_id' => $user->id,
            'residence_id' => $residence->id,
        ]);

        // Additive only: never removes the user's other groups.
        $this->grantResidentGroup($user);

        return new JsonResponse(['data' => [
            'residence_id' => $residence->id,
            'user_id' => $user->id,
            'username' => $user->username,
        ]], 201);
    }

    private function unbind(Residence $residence, int $userId): ResponseInterface
    {
        $deleted = ResidenceMembership::where('user_id', $userId)
            ->where('residence_id', $residence->id)->delete();

        $redemptions = InviteRedemption::where('user_id', $userId)
            ->where('residence_id', $residence->id)->get();

        foreach ($redemptions as $redemption) {
            $code = InviteCode::find($redemption->invite_code_id);

            if ($code && $code->used_count > 0) {
                $code->decrement('used_count');
            }

            $redemption->delete();
        }

        // Certification is what earns the resident group: once the user
        // holds no membership at all, the group goes away too. Only the
        // resident group is touched here, never merchant/official/mod.
        if (ResidenceMembership::where('user_id', $userId)->count() === 0) {
            $user = User::find($userId);
            $groupId = $this->residentGroupId();

            if ($user && $groupId > 0) {
                $user->groups()->detach([$groupId]);
            }
        }

        return new JsonResponse(['data' => [
            'removed' => $deleted > 0,
            'redemptions_removed' => count($redemptions),
        ]]);
    }

    /**
     * The certified-resident group: the settings mapping when set, group 6
     * otherwise (6 is the current mapping value). Returns 0 when the
     * resolved group does not exist, in which case no group is touched.
     */
    private function residentGroupId(): int
    {
        $groupId = (int) ($this->settings->get('hooey-residences.group_resident') ?: 6);

        return $groupId > 0 && Group::where('id', $groupId)->exists() ? $groupId : 0;
    }

    private function grantResidentGroup(User $user): void
    {
        $groupId = $this->residentGroupId();

        if ($groupId > 0) {
            $user->groups()->syncWithoutDetaching([$groupId]);
        }
    }
}
