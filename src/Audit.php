<?php

namespace Hooey\Residences;

use Carbon\Carbon;

/**
 * Append-only audit trail for certification actions. Writing is
 * best-effort inside the caller's transaction: if the audit table is
 * missing (migration not yet run) the main action must not fail, so
 * failures are swallowed here only.
 */
class Audit
{
    public static function log(
        ?int $actorId,
        string $action,
        ?int $targetUserId = null,
        ?int $residenceId = null,
        ?int $inviteId = null,
        array $detail = []
    ): void {
        try {
            ResidenceAuditLog::create([
                'actor_id' => $actorId,
                'action' => $action,
                'target_user_id' => $targetUserId,
                'residence_id' => $residenceId,
                'invite_id' => $inviteId,
                'detail' => $detail === [] ? null
                    : json_encode($detail, JSON_UNESCAPED_UNICODE),
                'created_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            // Audit must never break the audited action.
        }
    }
}
