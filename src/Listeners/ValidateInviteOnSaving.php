<?php

namespace Hooey\Residences\Listeners;

use Flarum\Foundation\ValidationException;
use Flarum\User\Event\Saving;
use Flarum\User\Guest;
use Hooey\Residences\GroupResolver;
use Hooey\Residences\InviteCode;
use Hooey\Residences\InviteLogic;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceMembership;

/**
 * Early invite validation for self-registration. This is a UX check
 * only; FulfillInviteOnRegistered re-validates atomically and is
 * authoritative under concurrency.
 *
 * Rules:
 *  - code looked up by SHA-256 hash (plaintext never stored);
 *  - bound code: certifies its assigned residence; a conflicting
 *    residence_id in the request is rejected;
 *  - unbound legacy owner/resident code: rejected unless the admin
 *    enabled hooey-residences.allow_unbound_invites (default off);
 *  - per-house member cap pre-checked here, enforced again at fulfill.
 */
class ValidateInviteOnSaving
{
    /** @var array<int, array{invite_id: int, residence_id: int|null}> */
    public static array $pending = [];

    public function __construct(protected GroupResolver $groups)
    {
    }

    public function handle(Saving $event): void
    {
        $user = $event->user;

        if ($user->exists) {
            return;
        }

        if (! ($event->actor instanceof Guest)) {
            return;
        }

        $attrs = $event->data['attributes'] ?? [];

        if (! empty($attrs['token'])) {
            return;
        }

        $code = trim((string) ($attrs['invite_code'] ?? ''));

        if ($code === '') {
            throw new ValidationException(['invite_code' => '注册需要提供邀请链接。']);
        }

        $invite = InviteCode::findByPlaintext($code);

        if (! $invite) {
            throw new ValidationException(['invite_code' => '邀请链接无效。']);
        }

        if ($invite->revoked_at !== null) {
            throw new ValidationException(['invite_code' => '邀请链接已作废。']);
        }

        if ($invite->isExpired()) {
            throw new ValidationException(['invite_code' => '邀请链接已过期。']);
        }

        if ($invite->isExhausted()) {
            throw new ValidationException(['invite_code' => '邀请链接已用完。']);
        }

        $requested = isset($attrs['residence_id']) && (int) $attrs['residence_id'] > 0
            ? (int) $attrs['residence_id'] : null;

        $resolved = InviteLogic::resolveResidence(
            $invite->assigned_residence_id ? (int) $invite->assigned_residence_id : null,
            $requested,
            $invite->requiresResidence(),
            $this->groups->allowUnboundInvites(),
            (string) $invite->type
        );

        if (! $resolved['ok']) {
            throw new ValidationException([
                ($invite->assigned_residence_id ? 'residence_id' : 'invite_code')
                    => $resolved['error'],
            ]);
        }

        $residenceId = $resolved['residence_id'];

        if ($residenceId !== null) {
            if (! Residence::where('id', $residenceId)->exists()) {
                throw new ValidationException(['residence_id' => '房屋不存在，请重新选择。']);
            }

            $cap = $this->groups->maxMembersPerHouse();
            if (InviteLogic::capReached(
                ResidenceMembership::activeCountForHouse($residenceId), $cap
            )) {
                throw new ValidationException([
                    'residence_id' => '该房屋已达到每户账号上限（'.$cap.' 个），请联系管理员处理。',
                ]);
            }
        }

        self::$pending[spl_object_id($user)] = [
            'invite_id' => (int) $invite->id,
            'residence_id' => $residenceId,
        ];
    }
}
