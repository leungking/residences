<?php

namespace Hooey\Residences;

/**
 * Residence label for display names, shown to logged-in viewers
 * only: "41栋四单元401" from the user's first active certified
 * membership. Labels are loaded once per request (one query) and
 * cached, mirroring VerifiedResident. Guests never receive these
 * labels: the displayName field getter checks the actor first.
 */
class DisplayNameLabel
{
    /** @var array<int, string>|null user_id => building+unit+room_no */
    private static ?array $labels = null;

    public static function forUser(int $userId): ?string
    {
        if (self::$labels === null) {
            self::$labels = [];
            $rows = ResidenceMembership::query()
                ->active()
                ->join('hooey_residences', 'hooey_residences.id', '=', 'hooey_residence_memberships.residence_id')
                ->orderBy('hooey_residence_memberships.id')
                ->get([
                    'hooey_residence_memberships.user_id',
                    'hooey_residences.building',
                    'hooey_residences.unit',
                    'hooey_residences.room_no',
                ]);
            foreach ($rows as $row) {
                $uid = (int) $row->user_id;
                // First active membership wins when a user holds several.
                if (!isset(self::$labels[$uid])) {
                    self::$labels[$uid] = $row->building.$row->unit.$row->room_no;
                }
            }
        }

        return self::$labels[$userId] ?? null;
    }

    public static function resetCache(): void
    {
        self::$labels = null;
    }
}
