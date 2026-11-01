<?php

namespace Hooey\Residences;

/**
 * Whether a user holds at least one residence certification.
 *
 * The verified user ids are loaded once per request and cached in memory,
 * so serializing many users (e.g. a discussion list) costs one query.
 */
class VerifiedResident
{
    private static ?array $verifiedIds = null;

    public static function isVerified(int $userId): bool
    {
        if (self::$verifiedIds === null) {
            self::$verifiedIds = ResidenceMembership::query()
                ->distinct()
                ->pluck('user_id')
                ->all();
        }

        return in_array($userId, self::$verifiedIds, true);
    }

    public static function resetCache(): void
    {
        self::$verifiedIds = null;
    }
}
