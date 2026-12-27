<?php

namespace Hooey\Residences;

use Carbon\Carbon;
use Flarum\Notification\NotificationSyncer;
use Flarum\User\User;
use Hooey\Residences\Notification\RoleBlueprint;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Additional identities on top of 认证住户, plus time-limited guests.
 *
 * Design (2026-12-28, user-approved logic):
 * - 楼栋联络员 / 业委会筹备组 / 小区志愿者 are NOT registration
 *   identities and have NO invite code. Only certified residents may
 *   hold them: a resident applies on /my-roles, an admin approves or
 *   rejects in the backend; an admin may also appoint directly.
 *   Approval/appointment joins the group, revocation leaves it, and
 *   losing resident certification drops the role automatically.
 * - 临时受邀人员 enter only through a 限时码 (invite type "guest"):
 *   registration joins the group for access_days, then the daily
 *   job removes the group and marks the access expired. Admins can
 *   extend or revoke early from the backend.
 * Every event appends a record row and sends in-site notifications.
 */
class RoleService
{
    /** role key => [group name, label, description] */
    public const ROLES = [
        'liaison' => ['楼栋联络员', '楼栋联络员', '本楼栋/单元的联络人：收集邻居反馈、传达小区通知'],
        'hoa_prep' => ['业委会筹备组', '业委会筹备组', '参与业委会成立筹备工作'],
        'volunteer' => ['小区志愿者', '小区志愿者', '参与小区活动与邻里互助志愿服务'],
    ];

    public const GUEST_GROUP = '临时受邀人员';

    public function __construct(
        protected GroupResolver $groups,
        protected NotificationSyncer $notifications
    ) {
    }

    public function groupIdForRole(string $role): ?int
    {
        return $this->groups->groupId($role);
    }

    public function guestGroupId(): ?int
    {
        return $this->groups->groupId('guest');
    }

    public function isCertifiedResident(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        $gid = $this->groups->residentGroupId();

        return $gid !== null && DB::table('group_user')
            ->where('user_id', $user->id)->where('group_id', $gid)->exists();
    }

    public function hasRole(User $user, string $role): bool
    {
        $gid = $this->groupIdForRole($role);

        return $gid !== null && DB::table('group_user')
            ->where('user_id', $user->id)->where('group_id', $gid)->exists();
    }

    /** Latest record per role for one user. */
    public function myStatus(User $user): array
    {
        $out = [];
        foreach (self::ROLES as $key => [$groupName, $label, $desc]) {
            $latest = DB::table('hooey_role_applications')
                ->where('user_id', $user->id)->where('role', $key)
                ->orderByDesc('id')->first();
            $out[] = [
                'role' => $key,
                'label' => $label,
                'description' => $desc,
                'active' => $this->hasRole($user, $key),
                'status' => $latest->status ?? null,
                'scope' => $latest->scope ?? null,
                'review_note' => $latest->review_note ?? null,
            ];
        }

        return $out;
    }

    /** 业委会成员 status for /my-roles (election-synced, read-only). */
    public function hoaMemberStatus(User $user): array
    {
        $gid = $this->groups->groupId('hoa_member');

        return [
            'active' => $gid !== null && DB::table('group_user')
                ->where('user_id', $user->id)->where('group_id', $gid)->exists(),
        ];
    }

    public function guestAccess(User $user): ?array
    {
        $row = DB::table('hooey_guest_access')->where('user_id', $user->id)->first();
        if (! $row) {
            return null;
        }

        return [
            'status' => $row->status,
            'expires_at' => $row->expires_at,
        ];
    }

    /** @throws \DomainException with a user-facing message */
    public function apply(User $user, string $role, ?string $note): void
    {
        if (! isset(self::ROLES[$role])) {
            throw new \DomainException('身份类型无效。');
        }
        if (! $this->isCertifiedResident($user)) {
            throw new \DomainException('仅认证住户可申请该身份，请先完成房屋认证。');
        }
        if ($this->hasRole($user, $role)) {
            throw new \DomainException('你已拥有该身份。');
        }
        $pending = DB::table('hooey_role_applications')
            ->where('user_id', $user->id)->where('role', $role)
            ->where('status', 'pending')->exists();
        if ($pending) {
            throw new \DomainException('申请已提交，等待管理员审核。');
        }
        $scope = $role === 'liaison' ? $this->liaisonScope($user) : null;
        $this->record($user, $role, 'pending', 'apply', $scope, $note, null, null);
        $this->notify($user, $role, 'pending', null, $user, true);
    }

    /** Admin decision on a pending application. */
    public function review(int $applicationId, bool $approve, ?string $reviewNote, User $admin): void
    {
        $app = DB::table('hooey_role_applications')->where('id', $applicationId)->first();
        if (! $app || $app->status !== 'pending') {
            throw new \DomainException('申请不存在或已处理。');
        }
        $user = User::findOrFail($app->user_id);
        if ($approve && ! $this->isCertifiedResident($user)) {
            throw new \DomainException('申请人已不是认证住户，不能通过。');
        }
        DB::table('hooey_role_applications')->where('id', $applicationId)->update([
            'status' => $approve ? 'approved' : 'rejected',
            'review_note' => $reviewNote,
            'reviewer_id' => $admin->id,
            'updated_at' => Carbon::now(),
        ]);
        if ($approve) {
            $this->joinGroup($user, $this->groupIdForRole($app->role));
        }
        Audit::log((int) $admin->id, 'role_review', (int) $user->id, null, null,
            ['role' => $app->role, 'approve' => $approve]);
        $this->notify($user, $app->role, $approve ? 'approved' : 'rejected', $reviewNote, $admin, false);
    }

    /** Admin appoints a certified resident directly (no application). */
    public function appoint(User $user, string $role, User $admin): void
    {
        if (! isset(self::ROLES[$role])) {
            throw new \DomainException('身份类型无效。');
        }
        if (! $this->isCertifiedResident($user)) {
            throw new \DomainException('仅认证住户可任命该身份。');
        }
        if ($this->hasRole($user, $role)) {
            throw new \DomainException('该用户已拥有该身份。');
        }
        $scope = $role === 'liaison' ? $this->liaisonScope($user) : null;
        $this->record($user, $role, 'approved', 'appoint', $scope, null, null, (int) $admin->id);
        $this->joinGroup($user, $this->groupIdForRole($role));
        Audit::log((int) $admin->id, 'role_appoint', (int) $user->id, null, null, ['role' => $role]);
        $this->notify($user, $role, 'approved', null, $admin, false);
    }

    public function revokeRole(User $user, string $role, ?string $note, ?User $admin, string $source = 'appoint'): void
    {
        $this->leaveGroup($user, $this->groupIdForRole($role));
        $this->record($user, $role, 'revoked', $source, null, null, $note, $admin ? (int) $admin->id : null);
        if ($admin) {
            Audit::log((int) $admin->id, 'role_revoke', (int) $user->id, null, null, ['role' => $role]);
        }
        $this->notify($user, $role, 'revoked', $note, $admin ?? $user, false);
    }

    // ---------------- temporary guests ----------------

    public function extendGuest(User $user, int $days, User $admin): void
    {
        $row = DB::table('hooey_guest_access')->where('user_id', $user->id)->first();
        if (! $row) {
            throw new \DomainException('该用户不是临时受邀人员。');
        }
        $base = Carbon::parse($row->expires_at);
        if ($base->isPast()) {
            $base = Carbon::now();
        }
        DB::table('hooey_guest_access')->where('user_id', $user->id)->update([
            'status' => 'active',
            'expires_at' => $base->addDays(max(1, min(365, $days))),
            'updated_at' => Carbon::now(),
        ]);
        $this->joinGroup($user, $this->guestGroupId());
        Audit::log((int) $admin->id, 'guest_extend', (int) $user->id, null, null, ['days' => $days]);
        $this->notify($user, 'guest', 'extended', null, $admin, false);
    }

    public function revokeGuest(User $user, User $admin): void
    {
        DB::table('hooey_guest_access')->where('user_id', $user->id)
            ->update(['status' => 'revoked', 'updated_at' => Carbon::now()]);
        $this->leaveGroup($user, $this->guestGroupId());
        Audit::log((int) $admin->id, 'guest_revoke', (int) $user->id, null, null, []);
        $this->notify($user, 'guest', 'revoked', null, $admin, false);
    }

    /**
     * Daily job: expire guest access, drop roles whose holder is no
     * longer a certified resident. Returns [guestsExpired, rolesDropped].
     */
    public function cleanup(): array
    {
        $now = Carbon::now();
        $expired = 0;
        $rows = DB::table('hooey_guest_access')
            ->where('status', 'active')->where('expires_at', '<=', $now)->get();
        foreach ($rows as $row) {
            $user = User::find($row->user_id);
            DB::table('hooey_guest_access')->where('id', $row->id)
                ->update(['status' => 'expired', 'updated_at' => $now]);
            if ($user) {
                $this->leaveGroup($user, $this->guestGroupId());
                $this->notify($user, 'guest', 'expired', null, $user, false);
            }
            $expired++;
        }

        $dropped = 0;
        $residentGid = $this->groups->residentGroupId();
        foreach (self::ROLES as $role => $_) {
            $gid = $this->groupIdForRole($role);
            if ($gid === null || $residentGid === null) {
                continue;
            }
            $memberIds = DB::table('group_user')->where('group_id', $gid)->pluck('user_id');
            foreach ($memberIds as $uid) {
                $stillResident = DB::table('group_user')
                    ->where('user_id', $uid)->where('group_id', $residentGid)->exists();
                $user = User::find($uid);
                if (! $stillResident && $user && ! $user->isAdmin()) {
                    $this->revokeRole($user, $role, '已不是认证住户，身份自动取消', null, 'system');
                    $dropped++;
                }
            }
        }

        return [$expired, $dropped];
    }

    // ---------------- helpers ----------------

    private function liaisonScope(User $user): ?string
    {
        $house = DB::table('hooey_residence_memberships as m')
            ->join('hooey_residences as r', 'r.id', '=', 'm.residence_id')
            ->where('m.user_id', $user->id)->where('m.status', 'active')
            ->select('r.building', 'r.unit')->first();

        return $house ? trim($house->building.$house->unit) : null;
    }

    private function record(User $user, string $role, string $status, string $source,
        ?string $scope, ?string $note, ?string $reviewNote, ?int $reviewerId): void
    {
        DB::table('hooey_role_applications')->insert([
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'source' => $source,
            'scope' => $scope,
            'note' => $note,
            'review_note' => $reviewNote,
            'reviewer_id' => $reviewerId,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    private function joinGroup(User $user, ?int $gid): void
    {
        if ($gid !== null && ! InviteLogic::isUnsafeGroupId($gid)) {
            DB::table('group_user')->insertOrIgnore([
                'user_id' => $user->id, 'group_id' => $gid,
            ]);
        }
    }

    private function leaveGroup(User $user, ?int $gid): void
    {
        if ($gid !== null) {
            DB::table('group_user')
                ->where('user_id', $user->id)->where('group_id', $gid)->delete();
        }
    }

    private function notify(User $user, string $role, string $status, ?string $note, User $from, bool $toAdmins): void
    {
        try {
            $blueprint = new RoleBlueprint($user, $role, $status, $note, $from);
            // Fresh notification every event (core sync would merge).
            DB::table('notifications')
                ->where('type', RoleBlueprint::getType())
                ->where('subject_id', $user->id)
                ->where('from_user_id', $from->id)
                ->delete();
            $recipients = [$user];
            if ($toAdmins) {
                $adminIds = DB::table('group_user')->where('group_id', 1)->pluck('user_id')->all();
                $recipients = User::whereIn('id', array_unique([...$adminIds, $user->id]))->get()->all();
            }
            $this->notifications->sync($blueprint, $recipients);
        } catch (\Throwable $e) {
            // Notifications must never block the workflow.
        }
    }
}
