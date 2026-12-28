<?php

namespace Hooey\Residences;

/**
 * Pure invite/group decision logic with no Flarum dependencies, so it can
 * be unit-tested with plain PHP (see tests/invite-logic-test.php).
 */
class InviteLogic
{
    /** Group ids that must never receive an invite/group mapping. */
    public const UNSAFE_GROUP_IDS = [1, 2]; // Admin, Guest

    /** Group ids that are legal but almost certainly a misconfiguration. */
    public const WARNING_GROUP_IDS = [3, 4]; // Member, Mod

    public static function hashCode(string $plaintext): string
    {
        return hash('sha256', strtoupper(trim($plaintext)));
    }

    public static function isHashedCode(string $stored): bool
    {
        return (bool) preg_match('/^[0-9a-f]{64}$/', $stored);
    }

    /** Display hint stored beside the hash, e.g. "AB••••YZ". */
    public static function maskCode(string $plaintext): string
    {
        $code = strtoupper(trim($plaintext));

        if (strlen($code) <= 4) {
            return '••••';
        }

        return substr($code, 0, 2).'••••'.substr($code, -2);
    }

    public static function isUnsafeGroupId(int $groupId): bool
    {
        return in_array($groupId, self::UNSAFE_GROUP_IDS, true);
    }

    public static function isWarningGroupId(int $groupId): bool
    {
        return in_array($groupId, self::WARNING_GROUP_IDS, true);
    }

    /**
     * Admin list status. Precedence: revoked > used (exhausted) >
     * expired > partial > unused.
     */
    public static function status(bool $revoked, int $usedCount, int $maxUses, bool $expired): string
    {
        if ($revoked) {
            return 'revoked';
        }
        if ($usedCount >= $maxUses) {
            return 'used';
        }
        if ($expired) {
            return 'expired';
        }
        if ($usedCount > 0) {
            return 'partial';
        }

        return 'unused';
    }

    public static function capReached(int $activeMembers, int $cap): bool
    {
        return $cap > 0 && $activeMembers >= $cap;
    }

    /**
     * Decide which residence a redemption certifies.
     *
     * Bound code: the assigned residence always wins; a conflicting
     * user-supplied residence_id is rejected (never silently swapped).
     * Unbound legacy code for a residence-requiring type: only usable
     * when the admin explicitly enabled allow_unbound_invites, and then
     * the user must still pick a valid residence.
     *
     * @return array{ok: bool, residence_id: int|null, error: string|null}
     */
    public static function resolveResidence(
        ?int $assignedResidenceId,
        ?int $requestedResidenceId,
        bool $requiresResidence,
        bool $allowUnbound,
        string $type = ''
    ): array {
        // Only resident links bind a house. Owner links are universal
        // (registrant picks room; any legacy assignment is ignored);
        // merchant/official/guest never certify a house.
        if (in_array($type, ['merchant', 'official', 'guest'], true)) {
            return ['ok' => true, 'residence_id' => null, 'error' => null];
        }
        if ($type === 'owner') {
            $assignedResidenceId = null;
        }
        if ($assignedResidenceId !== null && $assignedResidenceId > 0) {
            if ($requestedResidenceId !== null && $requestedResidenceId > 0
                && $requestedResidenceId !== $assignedResidenceId) {
                return ['ok' => false, 'residence_id' => null,
                    'error' => '所选房屋与邀请链接绑定的房屋不一致。'];
            }

            return ['ok' => true, 'residence_id' => $assignedResidenceId, 'error' => null];
        }

        if (! $requiresResidence) {
            return ['ok' => true, 'residence_id' => null, 'error' => null];
        }

        // Universal owner code (2026-12-28 design): not bound to a
        // house; the registrant picks their own room number and is
        // certified immediately with no review. Logged-in display
        // name shows room + nickname, so the community supervises.
        if ($type !== 'owner' && ! $allowUnbound) {
            return ['ok' => false, 'residence_id' => null,
                'error' => '该邀请链接未绑定房屋，已停用，请联系管理员换发。'];
        }

        if ($requestedResidenceId === null || $requestedResidenceId <= 0) {
            return ['ok' => false, 'residence_id' => null,
                'error' => $type === 'owner' ? '请选填你的房号。' : '住户邀请链接必须提供有效房屋。'];
        }

        return ['ok' => true, 'residence_id' => $requestedResidenceId, 'error' => null];
    }
}
