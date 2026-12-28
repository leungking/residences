<?php

namespace Hooey\Residences;

/**
 * Pure 房号异议 (house-number dispute) rules, no Flarum bootstrap, so
 * tests/house-dispute-logic-test.php can exercise every branch.
 *
 * Flow: a certified member sees the other certified accounts of the
 * SAME house on /my-houses (display names already show 房号 · 昵称 to
 * logged-in viewers, so housemates mutually supervise) and may report
 * one of them as 冒填/填错 with a reason. An admin then either rejects
 * the dispute or revokes the reported account's certification for that
 * house. Admin house-number correction (membership move) is untouched.
 */
class HouseDisputeLogic
{
    public const STATUSES = ['pending', 'rejected', 'revoked'];
    public const ACTIONS = ['reject', 'revoke'];
    public const REASON_MIN = 5;
    public const REASON_MAX = 1000;
    public const NOTE_MAX = 500;

    /**
     * Setting switch, default ON: only an explicit off value disables
     * the feature; a missing setting (pre-upgrade rows) stays enabled.
     */
    public static function isEnabledSetting(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (is_bool($value)) {
            return $value;
        }

        return ! in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    /** Returns an error message, or null when the reason is usable. */
    public static function reasonError(string $reason): ?string
    {
        $length = mb_strlen(trim($reason));
        if ($length < self::REASON_MIN || $length > self::REASON_MAX) {
            return '请填写举报理由（'.self::REASON_MIN.'-'.self::REASON_MAX.' 字），如冒填或填错房号的依据。';
        }

        return null;
    }

    public static function noteError(string $note): ?string
    {
        return mb_strlen(trim($note)) > self::NOTE_MAX
            ? '处理备注不能超过 '.self::NOTE_MAX.' 字。'
            : null;
    }

    /**
     * Who may report whom. Returns an error message, or null when the
     * report may be filed. Order is deliberate: feature/account gates
     * first, then self, then same-house membership on BOTH sides (an
     * outsider must not even learn the house's member list, and a
     * target who is no longer certified for the house needs no
     * dispute), then the duplicate-pending guard.
     */
    public static function reportError(
        bool $enabled,
        bool $actorActive,
        bool $isSelf,
        bool $actorSameHouse,
        bool $targetSameHouse,
        bool $hasPendingDuplicate
    ): ?string {
        if (! $enabled) {
            return '房号异议功能已关闭。';
        }
        if (! $actorActive) {
            return '账号未激活（邮箱未确认或已被停用），不能提交房号异议。';
        }
        if ($isSelf) {
            return '不能举报自己；自己的房号填错请用「认证纠错」。';
        }
        if (! $actorSameHouse) {
            return '只有本户已认证成员才能举报本户账号。';
        }
        if (! $targetSameHouse) {
            return '被举报账号不是本户已认证成员，无需异议。';
        }
        if ($hasPendingDuplicate) {
            return '你已举报过该账号，正在待处理，请勿重复提交。';
        }

        return null;
    }

    /** Admin review gate: only a pending dispute, only a known action. */
    public static function reviewError(string $status, string $action): ?string
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return '处理动作无效（reject/revoke）。';
        }
        if ($status !== 'pending') {
            return '该异议已处理，不能重复处理。';
        }

        return null;
    }

    /** Terminal status an admin action lands on. */
    public static function statusForAction(string $action): ?string
    {
        return match ($action) {
            'reject' => 'rejected',
            'revoke' => 'revoked',
            default => null,
        };
    }

    /**
     * Revoking the certification settles every pending dispute against
     * the same account+house (other housemates may have reported too);
     * rejecting settles only the dispute in hand.
     */
    public static function closesSiblingPending(string $action): bool
    {
        return $action === 'revoke';
    }
}
