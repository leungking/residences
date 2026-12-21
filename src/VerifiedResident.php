<?php

namespace Hooey\Residences;

/**
 * Whether a user holds at least one ACTIVE residence certification
 * (status=active and not expired). Pending/revoked memberships and
 * expired tenant memberships do not count.
 *
 * The verified user ids are loaded once per request and cached in
 * memory, so serializing many users costs one query. Callers that
 * change memberships mid-request should call resetCache().
 */
class VerifiedResident
{
    /** @var int[]|null */
    private static ?array $verifiedIds = null;

    public static function isVerified(int $userId): bool
    {
        if (self::$verifiedIds === null) {
            self::$verifiedIds = array_map('intval', ResidenceMembership::query()
                ->active()
                ->distinct()
                ->pluck('user_id')
                ->all());
        }

        return in_array($userId, self::$verifiedIds, true);
    }

    public static function resetCache(): void
    {
        self::$verifiedIds = null;
    }
}
