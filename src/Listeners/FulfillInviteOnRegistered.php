<?php

namespace Hooey\Residences\Listeners;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Event\Registered;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\ResidenceMembership;

/**
 * Applies the side effects of a validated invite registration:
 * residence membership (owner/resident codes), redemption record,
 * used_count increment, and group assignment.
 *
 * Group assignment is NOT hardcoded: it reads the settings keys
 * hooey-residences.group_resident / group_merchant / group_official.
 * Owner-type codes grant the resident group (the former owner group was
 * merged into residents in the 2026-10-26 simplification; the owner code
 * type is still recorded on the redemption for display). When a key is
 * unset, no group is assigned.
 */
class FulfillInviteOnRegistered
{
    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function handle(Registered $event): void
    {
        $user = $event->user;
        $key = spl_object_id($user);
        $pending = ValidateInviteOnSaving::$pending[$key] ?? null;

        if (! $pending) {
            return;
        }

        unset(ValidateInviteOnSaving::$pending[$key]);

        $invite = $pending['code'];
        $residenceId = $pending['residence_id'];

        if ($residenceId) {
            ResidenceMembership::firstOrCreate([
                'user_id' => $user->id,
                'residence_id' => $residenceId,
            ]);
        }

        InviteRedemption::create([
            'invite_code_id' => $invite->id,
            'user_id' => $user->id,
            'residence_id' => $residenceId,
        ]);

        $invite->increment('used_count');

        // Owner codes grant the resident group (owner group merged away).
        $groupKey = $invite->type === 'owner' ? 'resident' : $invite->type;
        $groupId = (int) ($this->settings->get('hooey-residences.group_'.$groupKey) ?: 0);

        if ($groupId > 0 && Group::where('id', $groupId)->exists()) {
            $user->groups()->syncWithoutDetaching([$groupId]);
        }
    }
}
