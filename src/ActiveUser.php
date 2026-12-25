<?php

namespace Hooey\Residences;

use Flarum\User\User;

/**
 * Single "active account" definition shared by this extension's
 * endpoints (and mirrored by election / repair-form / complaint-helper):
 * logged in, email confirmed, and not currently suspended. The
 * suspended_until attribute only exists when flarum/suspend is
 * installed; when absent it reads as null and never blocks anyone.
 */
class ActiveUser
{
    public static function isActive(?User $user): bool
    {
        if ($user === null || $user->isGuest()) {
            return false;
        }

        if (! (bool) $user->getAttribute('is_email_confirmed')) {
            return false;
        }

        $suspendedUntil = $user->getAttribute('suspended_until');

        if ($suspendedUntil !== null && $suspendedUntil !== '') {
            $until = $suspendedUntil instanceof \DateTimeInterface
                ? $suspendedUntil->getTimestamp()
                : strtotime((string) $suspendedUntil);

            if ($until !== false && $until > time()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Public display name that never falls back to the random backend
     * username: residents without a nickname appear as 新邻居.
     */
    public static function displayName(User $user): string
    {
        $nickname = trim((string) ($user->getAttribute('nickname') ?? ''));

        return $nickname !== '' ? $nickname : '新邻居';
    }
}
