<?php

namespace Hooey\Residences\Listeners;

use Carbon\Carbon;
use Flarum\User\Event\Registered;
use Hooey\Residences\Audit;
use Hooey\Residences\GroupResolver;
use Hooey\Residences\InviteCode;
use Hooey\Residences\InviteRedemption;
use Hooey\Residences\ResidenceService;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Authoritative, atomic invite redemption.
 *
 * Everything happens in one transaction and the code is consumed with
 * a conditional UPDATE (used_count < max_uses, not revoked, not
 * expired), so concurrent registrations can never exceed max_uses:
 * the loser updates 0 rows, the whole transaction rolls back (no
 * membership, no redemption), and the failure is audit-logged. The
 * user account itself already exists at this point (Registered fires
 * after save); a lost race leaves an uncertified account that an
 * admin can bind manually — it never leaves a half-certification.
 *
 * Group assignment resolves through GroupResolver (setting, else the
 * group named 认证住户 / 商家 / 物业服务). Owner codes grant the
 * resident group.
 *
 * Merchant codes: when the merchant-certification table exists
 * (group-buy extension), the account is marked 待补齐
 * (hooey_merchant_certs.status='incomplete') and does NOT join the
 * merchant group yet — no merchant badge, no merchant-board posting,
 * no clear-price fields. Completing the shop profile on
 * /merchant-cert approves it automatically (the code itself is the
 * certification; no second manual review) and joins the group then.
 * Without that table the merchant group is granted as before.
 */
class FulfillInviteOnRegistered
{
    public function __construct(
        protected GroupResolver $groups,
        protected ResidenceService $service
    ) {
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

        $inviteId = $pending['invite_id'];
        $residenceId = $pending['residence_id'];

        try {
            DB::transaction(function () use ($user, $inviteId, $residenceId) {
                $now = Carbon::now();

                $consumed = DB::table('hooey_invite_codes')
                    ->where('id', $inviteId)
                    ->whereColumn('used_count', '<', 'max_uses')
                    ->whereNull('revoked_at')
                    ->where(function ($q) use ($now) {
                        $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                    })
                    ->update([
                        'used_count' => DB::raw('used_count + 1'),
                        'updated_at' => $now,
                    ]);

                if ($consumed !== 1) {
                    throw new \DomainException('邀请链接已被用完、作废或过期。');
                }

                $invite = InviteCode::findOrFail($inviteId);

                // Only resident links bind a house (assigned wins);
                // owner links use the registrant-picked room; merchant/
                // official/guest never grant house membership.
                $effectiveResidenceId = $invite->type === 'resident'
                    ? ($invite->assigned_residence_id ? (int) $invite->assigned_residence_id : null)
                    : ($invite->type === 'owner' ? $residenceId : null);

                if ($effectiveResidenceId !== null) {
                    // Throws DomainException at the per-house cap,
                    // rolling back the consumption above.
                    $this->service->grantMembership(
                        (int) $user->id,
                        $effectiveResidenceId,
                        $invite->type === 'owner' ? 'owner' : 'family'
                    );
                }

                InviteRedemption::create([
                    'invite_code_id' => $inviteId,
                    'user_id' => $user->id,
                    'residence_id' => $effectiveResidenceId,
                ]);

                if ($invite->type === 'merchant'
                    && DB::schema()->hasTable('hooey_merchant_certs')) {
                    $exists = DB::table('hooey_merchant_certs')
                        ->where('user_id', $user->id)->exists();
                    if (! $exists) {
                        DB::table('hooey_merchant_certs')->insert([
                            'user_id' => $user->id,
                            'shop_name' => '',
                            'category' => '',
                            'contact' => '',
                            'intro' => null,
                            'status' => 'incomplete',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                } else {
                    $groupKey = $invite->type === 'owner' ? 'resident' : $invite->type;
                    $this->service->grantMappedGroup($user, $groupKey);
                }

                if ($invite->type === 'guest') {
                    // 限时邀请链接: record the access window; the daily job
                    // removes the group when it ends.
                    $days = max(1, min(365, (int) ($invite->access_days ?: 30)));
                    DB::table('hooey_guest_access')->insertOrIgnore([
                        'user_id' => $user->id,
                        'invite_code_id' => $inviteId,
                        'status' => 'active',
                        'expires_at' => $now->copy()->addDays($days),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                Audit::log((int) $user->id, 'invite_redeem', (int) $user->id,
                    $effectiveResidenceId, $inviteId, ['type' => $invite->type]);
            });
        } catch (\Throwable $e) {
            Audit::log((int) $user->id, 'invite_redeem_failed', (int) $user->id,
                $residenceId, $inviteId, ['error' => $e->getMessage()]);
        }
    }
}
