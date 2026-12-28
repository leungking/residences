<?php

namespace Hooey\Residences;

use Carbon\Carbon;
use Flarum\Notification\NotificationSyncer;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Hooey\Residences\Notification\HouseDisputeBlueprint;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * 房号异议 workflow: same-house member list, report submission, admin
 * review (reject / revoke certification) and in-site notifications to
 * admins + reporter + reported on every event. Notifications are
 * best-effort and never block the workflow (RoleService precedent).
 */
class HouseDisputeService
{
    public const SETTING_KEY = 'hooey-residences.house_disputes_enabled';

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected NotificationSyncer $notifications,
        protected ResidenceService $residences
    ) {
    }

    public function enabled(): bool
    {
        return HouseDisputeLogic::isEnabledSetting($this->settings->get(self::SETTING_KEY))
            && $this->tableExists();
    }

    /** Pre-migration safety: feature reads as disabled, never a 500. */
    public function tableExists(): bool
    {
        try {
            return DB::connection()->getSchemaBuilder()->hasTable('hooey_house_disputes');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Houses the actor is actively certified for, each with its active
     * certified accounts (nickname/role/count). There is deliberately
     * no residence_id parameter: an outsider (or guest, gated by the
     * controller) can never enumerate another house's members.
     */
    public function myHouseMembers(User $actor): array
    {
        if (! $this->enabled() || ! ActiveUser::isActive($actor)) {
            return ['enabled' => $this->enabled(), 'houses' => [], 'my_disputes' => []];
        }

        $myMemberships = ResidenceMembership::query()->active()
            ->where('user_id', $actor->id)
            ->with('residence')
            ->orderBy('id')
            ->get();

        $myPending = HouseDispute::where('reporter_id', $actor->id)
            ->where('status', 'pending')
            ->get()
            ->keyBy(fn (HouseDispute $d) => $d->residence_id.':'.$d->reported_user_id);

        $houses = [];
        foreach ($myMemberships as $mine) {
            $residence = $mine->residence;
            if (! $residence) {
                continue;
            }

            $members = ResidenceMembership::query()->active()
                ->where('residence_id', $residence->id)
                ->with('user')
                ->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'family' THEN 1 ELSE 2 END")
                ->orderBy('id')
                ->get();

            $rows = [];
            foreach ($members as $membership) {
                $user = $membership->user;
                if (! $user) {
                    continue;
                }
                $isSelf = (int) $user->id === (int) $actor->id;
                $pending = $myPending->get($residence->id.':'.$user->id);
                $rows[] = [
                    'user_id' => (int) $user->id,
                    // Nickname only (新邻居 fallback): the random
                    // backend username, email etc. never reach housemates.
                    'nickname' => ActiveUser::displayName($user),
                    'role' => $membership->role,
                    'is_self' => $isSelf,
                    'certified_at' => $membership->approved_at
                        ? $membership->approved_at->toDateString()
                        : ($membership->created_at ? $membership->created_at->toDateString() : null),
                    'can_report' => ! $isSelf && $pending === null,
                    'my_pending_dispute_id' => $pending ? (int) $pending->id : null,
                ];
            }

            $houses[] = [
                'residence_id' => (int) $residence->id,
                'house_label' => $residence->label(),
                'member_count' => count($rows),
                'members' => $rows,
            ];
        }

        $myDisputes = HouseDispute::where('reporter_id', $actor->id)
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get()
            ->map(fn (HouseDispute $d) => $d->toApiArray())
            ->all();

        return ['enabled' => true, 'houses' => $houses, 'my_disputes' => $myDisputes];
    }

    /**
     * File a dispute. All gates re-checked inside a transaction that
     * locks the house row, so two simultaneous submissions by the same
     * reporter against the same account cannot both land as pending.
     *
     * @throws \DomainException with a user-facing message
     */
    public function submit(User $actor, int $residenceId, int $reportedUserId, string $reason): HouseDispute
    {
        $reason = trim($reason);
        if ($error = HouseDisputeLogic::reasonError($reason)) {
            throw new \DomainException($error);
        }

        $dispute = DB::transaction(function () use ($actor, $residenceId, $reportedUserId, $reason) {
            $residence = $residenceId > 0
                ? Residence::where('id', $residenceId)->lockForUpdate()->first()
                : null;

            $actorSameHouse = $residence !== null && ResidenceMembership::query()->active()
                ->where('user_id', $actor->id)
                ->where('residence_id', $residence->id)->exists();

            $targetMembership = $residence !== null && $reportedUserId > 0
                ? ResidenceMembership::query()->active()
                    ->where('user_id', $reportedUserId)
                    ->where('residence_id', $residence->id)
                    ->lockForUpdate()->first()
                : null;

            $hasPendingDuplicate = $residence !== null && HouseDispute::where('reporter_id', $actor->id)
                ->where('reported_user_id', $reportedUserId)
                ->where('residence_id', $residence->id)
                ->where('status', 'pending')
                // first(), not exists(): a locking clause inside an
                // EXISTS subquery is rejected by MySQL.
                ->lockForUpdate()->first() !== null;

            $error = HouseDisputeLogic::reportError(
                $this->enabled(),
                ActiveUser::isActive($actor),
                (int) $actor->id === $reportedUserId,
                $actorSameHouse,
                $targetMembership !== null,
                $hasPendingDuplicate
            );
            if ($error !== null) {
                throw new \DomainException($error);
            }

            $reported = User::findOrFail($reportedUserId);

            $dispute = HouseDispute::create([
                'residence_id' => (int) $residence->id,
                'reporter_id' => (int) $actor->id,
                'reported_user_id' => $reportedUserId,
                'reporter_name' => ActiveUser::displayName($actor),
                'reported_name' => ActiveUser::displayName($reported),
                'house_label' => $residence->label(),
                'reported_role' => $targetMembership->role,
                'reason' => $reason,
                'status' => 'pending',
            ]);

            Audit::log((int) $actor->id, 'house_dispute_submit', $reportedUserId,
                (int) $residence->id, null, ['dispute_id' => (int) $dispute->id]);

            return $dispute;
        });

        $this->notify($dispute, 'submitted', $actor);

        return $dispute;
    }

    /**
     * Admin handling: 'reject' （驳回异议， certification untouched) or
     * 'revoke' （撤销被举报认证 for that house + resident-group resync;
     * sibling pending disputes against the same account+house close
     * with it). The existing admin 改房号 (membership move) stays
     * available for the 填错-but-real-resident case.
     *
     * @return array{dispute: HouseDispute, closed_ids: int[], membership_removed: bool}
     * @throws \DomainException with a user-facing message
     */
    public function review(User $admin, int $disputeId, string $action, string $note = ''): array
    {
        $note = trim($note);
        if ($error = HouseDisputeLogic::noteError($note)) {
            throw new \DomainException($error);
        }

        $result = DB::transaction(function () use ($admin, $disputeId, $action, $note) {
            $dispute = HouseDispute::where('id', $disputeId)->lockForUpdate()->first();
            if (! $dispute) {
                throw new \DomainException('房号异议不存在。');
            }
            if ($error = HouseDisputeLogic::reviewError((string) $dispute->status, $action)) {
                throw new \DomainException($error);
            }

            $membershipRemoved = false;
            if ($action === 'revoke' && $dispute->residence_id && $dispute->reported_user_id) {
                $membershipRemoved = $this->residences->removeMembership(
                    (int) $dispute->reported_user_id, (int) $dispute->residence_id
                );
                $reported = User::find($dispute->reported_user_id);
                if ($reported) {
                    $this->residences->syncResidentGroup($reported);
                }
            }

            $status = HouseDisputeLogic::statusForAction($action);
            $now = Carbon::now();

            $siblings = collect();
            if (HouseDisputeLogic::closesSiblingPending($action)
                && $dispute->residence_id && $dispute->reported_user_id) {
                $siblings = HouseDispute::where('reported_user_id', $dispute->reported_user_id)
                    ->where('residence_id', $dispute->residence_id)
                    ->where('status', 'pending')
                    ->where('id', '!=', $dispute->id)
                    ->lockForUpdate()->get();
            }

            foreach (collect([$dispute])->concat($siblings) as $row) {
                $isMain = (int) $row->id === (int) $dispute->id;
                $row->fill([
                    'status' => $status,
                    'reviewed_by' => (int) $admin->id,
                    'reviewed_at' => $now,
                    'review_note' => $note !== '' ? $note
                        : ($isMain ? null : '同户异议已处理，认证已撤销。'),
                ])->save();

                Audit::log((int) $admin->id,
                    $action === 'revoke' ? 'house_dispute_revoke' : 'house_dispute_reject',
                    $row->reported_user_id ? (int) $row->reported_user_id : null,
                    $row->residence_id ? (int) $row->residence_id : null,
                    null, [
                        'dispute_id' => (int) $row->id,
                        'reporter_id' => $row->reporter_id ? (int) $row->reporter_id : null,
                        'membership_removed' => $membershipRemoved,
                        'auto_closed' => ! $isMain,
                    ]);
            }

            return [
                'dispute' => $dispute,
                'closed' => collect([$dispute])->concat($siblings)->all(),
                'membership_removed' => $membershipRemoved,
            ];
        });

        foreach ($result['closed'] as $closed) {
            $this->notify($closed, HouseDisputeLogic::statusForAction($action), $admin);
        }

        return [
            'dispute' => $result['dispute'],
            'closed_ids' => array_map(fn (HouseDispute $d) => (int) $d->id, $result['closed']),
            'membership_removed' => $result['membership_removed'],
        ];
    }

    /**
     * In-site notification to admins + reporter + reported. Prior rows
     * for the same type/subject/from/recipients are cleared first so
     * each event lands as a fresh notification instead of merging
     * (core sync identity), without touching other recipients' rows.
     */
    private function notify(HouseDispute $dispute, string $status, User $from): void
    {
        try {
            $reported = $dispute->reported_user_id
                ? User::find($dispute->reported_user_id) : null;
            // Reported account deleted since submission: fall back to
            // the reporter (then the actor) as notification subject so
            // admins + reporter still get the outcome.
            $subject = $reported
                ?? ($dispute->reporter_id ? User::find($dispute->reporter_id) : null)
                ?? $from;

            $adminIds = DB::table('group_user')->where('group_id', 1)
                ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $recipientIds = array_values(array_unique(array_filter([
                ...$adminIds,
                $dispute->reporter_id ? (int) $dispute->reporter_id : null,
                $reported ? (int) $reported->id : null,
            ])));
            $recipients = User::whereIn('id', $recipientIds)->get()->all();
            if ($recipients === []) {
                return;
            }

            DB::table('notifications')
                ->where('type', HouseDisputeBlueprint::getType())
                ->where('subject_id', $subject->id)
                ->where('from_user_id', $from->id)
                ->whereIn('user_id', $recipientIds)
                ->delete();

            $this->notifications->sync(new HouseDisputeBlueprint(
                $subject,
                $status,
                (int) $dispute->id,
                $dispute->house_label,
                $dispute->reporter_name,
                $dispute->reported_name,
                $dispute->reason,
                $dispute->review_note,
                $from
            ), $recipients);
        } catch (\Throwable $e) {
            // Notifications must never block the workflow.
        }
    }
}
