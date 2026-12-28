<?php

namespace Hooey\Residences;

use Carbon\Carbon;
use Flarum\User\User;

/**
 * Shared membership mutations: cap enforcement, upsert semantics and
 * resident-group synchronisation. Callers wrap multi-step work in a
 * DB transaction; these helpers assume they run inside one when
 * atomicity matters.
 */
class ResidenceService
{
    public function __construct(protected GroupResolver $groups)
    {
    }

    /**
     * Create or reactivate an active membership.
     *
     * @throws \DomainException when the per-house cap is reached and
     *                          $overrideCap is false.
     */
    public function grantMembership(
        int $userId,
        int $residenceId,
        string $role = 'owner',
        ?int $approvedBy = null,
        bool $overrideCap = false,
        ?Carbon $expiresAt = null
    ): ResidenceMembership {
        if (! in_array($role, ResidenceMembership::ROLES, true)) {
            $role = 'owner';
        }

        // Lock the house row so concurrent grants for the same house
        // serialize and the cap check below cannot race.
        Residence::where('id', $residenceId)->lockForUpdate()->first();

        $existing = ResidenceMembership::where('user_id', $userId)
            ->where('residence_id', $residenceId)
            ->lockForUpdate()
            ->first();

        if ($existing && $existing->status === 'active'
            && ($existing->expires_at === null || $existing->expires_at->isFuture())) {
            // Role correction (admin bind / owner code after a
            // resident code): update in place, no extra slot used.
            if ($existing->role !== $role) {
                $existing->role = $role;
                $existing->approved_by = $approvedBy;
                $existing->save();
                VerifiedResident::resetCache();
            }

            return $existing;
        }

        if (! $overrideCap) {
            $cap = $this->groups->maxMembersPerHouse();
            $count = ResidenceMembership::activeCountForHouse($residenceId);
            if (InviteLogic::capReached($count, $cap)) {
                throw new \DomainException(
                    '该房屋已达到每户账号上限（'.$cap.' 个），请联系管理员处理。'
                );
            }
        }

        $attributes = [
            'role' => $role,
            'status' => 'active',
            'approved_by' => $approvedBy,
            'approved_at' => Carbon::now(),
            'expires_at' => $expiresAt,
        ];

        if ($existing) {
            $existing->fill($attributes)->save();
            VerifiedResident::resetCache();

            return $existing;
        }

        $membership = ResidenceMembership::create(array_merge($attributes, [
            'user_id' => $userId,
            'residence_id' => $residenceId,
        ]));
        VerifiedResident::resetCache();

        return $membership;
    }

    public function removeMembership(int $userId, int $residenceId): bool
    {
        $deleted = ResidenceMembership::where('user_id', $userId)
            ->where('residence_id', $residenceId)
            ->delete();
        VerifiedResident::resetCache();

        return $deleted > 0;
    }

    /**
     * Resident group follows certification: granted while the user
     * holds any active membership, removed when they hold none.
     * Only the resolved resident group is touched.
     */
    public function syncResidentGroup(User $user): void
    {
        $groupId = $this->groups->residentGroupId();

        if ($groupId === null) {
            return;
        }

        if (ResidenceMembership::userHasActiveMembership((int) $user->id)) {
            $user->groups()->syncWithoutDetaching([$groupId]);
        } else {
            $user->groups()->detach([$groupId]);
        }
    }

    /** Grant a mapped group (merchant/official/resident) if resolved. */
    public function grantMappedGroup(User $user, string $key): void
    {
        $groupId = $this->groups->groupId($key);

        if ($groupId !== null) {
            $user->groups()->syncWithoutDetaching([$groupId]);
        }
    }
}
