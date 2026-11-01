<?php

namespace Hooey\Residences\Listeners;

use Flarum\Foundation\ValidationException;
use Flarum\User\Event\Saving;
use Flarum\User\Guest;
use Hooey\Residences\InviteCode;
use Hooey\Residences\Residence;

/**
 * Backend-enforced invite validation for self-registration.
 *
 * Runs on every user save, but only enforces when a guest creates a new
 * user (i.e. self-registration). Admin-created users and provider
 * (OAuth token) registrations bypass it. Validated data is stashed
 * in-memory keyed by object id so FulfillInviteOnRegistered can apply
 * the side effects after the user exists; the stash dies with the request.
 */
class ValidateInviteOnSaving
{
    /** @var array<int, array{code: InviteCode, residence_id: int|null}> */
    public static array $pending = [];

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
            throw new ValidationException(['invite_code' => '注册需要提供邀请码。']);
        }

        $invite = InviteCode::where('code', $code)->first();

        if (! $invite) {
            throw new ValidationException(['invite_code' => '邀请码无效。']);
        }

        if ($invite->revoked_at !== null) {
            throw new ValidationException(['invite_code' => '邀请码已作废。']);
        }

        if ($invite->isExpired()) {
            throw new ValidationException(['invite_code' => '邀请码已过期。']);
        }

        if ($invite->isExhausted()) {
            throw new ValidationException(['invite_code' => '邀请码已用完。']);
        }

        $residenceId = null;

        if ($invite->requiresResidence()) {
            $residenceId = (int) ($attrs['residence_id'] ?? 0);

            if ($residenceId <= 0 || ! Residence::where('id', $residenceId)->exists()) {
                throw new ValidationException(['residence_id' => '住户类邀请码必须提供有效房屋。']);
            }
        }

        self::$pending[spl_object_id($user)] = [
            'code' => $invite,
            'residence_id' => $residenceId,
        ];
    }
}
