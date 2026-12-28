<?php

namespace Hooey\Residences;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Notification\NotificationSyncer;
use Flarum\Post\CommentPost;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Illuminate\Contracts\Events\Dispatcher;
use Flarum\User\User;
use Hooey\Residences\Notification\RoleBlueprint;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Additional identities on top of 认证住户, plus time-limited guests.
 *
 * Design (2026-12-28, user-approved logic):
 * - 楼栋联络员 / 业委会筹备组 / 小区志愿者 / 业委会成员 are NOT
 *   registration identities and have NO invite code. Only certified
 *   residents may hold them, and applying is an election, never a
 *   backend approval: applying on /my-roles auto-posts a campaign
 *   discussion in the committee-prep board, certified residents vote
 *   support/oppose in that discussion (one vote each, changeable, no
 *   self-vote), and at the deadline (or when an admin closes and
 *   publishes early) the result is replied in the same discussion.
 *   Passing (support >= min_support and, when configured, support >
 *   oppose) joins the group. Admins only publish/cancel for
 *   violations; a clearly labelled special appointment channel
 *   remains for exceptional cases. Revocation leaves the group and
 *   losing resident certification drops the role automatically.
 * - 临时受邀人员 enter only through a 限时邀请链接 (invite type "guest"):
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
        'hoa_member' => ['业委会成员', '业委会成员', '参与业委会工作'],
    ];

    public const GUEST_GROUP = '临时受邀人员';

    public function __construct(
        protected GroupResolver $groups,
        protected NotificationSyncer $notifications,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    /** Election settings (admin-configurable, see roles backend tab). */
    public function electionConfig(): array
    {
        $days = (int) $this->settings->get('hooey-residences.role_vote_days', 7);
        $min = (int) $this->settings->get('hooey-residences.role_vote_min_support', 3);
        $majority = $this->settings->get('hooey-residences.role_vote_require_majority', 1);
        $slug = trim((string) $this->settings->get('hooey-residences.role_election_tag_slug', 'hoa'));

        return [
            'vote_days' => max(1, min(60, $days ?: 7)),
            'min_support' => max(1, min(1000, $min ?: 3)),
            'require_majority' => ! in_array(strtolower(trim((string) $majority)), ['0', 'false', 'no', 'off', ''], true),
            'tag_slug' => $slug !== '' ? $slug : 'hoa',
        ];
    }

    public function saveElectionConfig(array $input, User $admin): void
    {
        $days = max(1, min(60, (int) ($input['vote_days'] ?? 7)));
        $min = max(1, min(1000, (int) ($input['min_support'] ?? 3)));
        $majority = ! empty($input['require_majority']);
        $slug = trim((string) ($input['tag_slug'] ?? 'hoa'));
        if ($slug === '' || mb_strlen($slug) > 64) {
            throw new \DomainException('竞选板块标签 slug 无效。');
        }
        if (! Tag::where('slug', $slug)->exists()) {
            throw new \DomainException('竞选板块标签不存在：'.$slug);
        }
        $this->settings->set('hooey-residences.role_vote_days', (string) $days);
        $this->settings->set('hooey-residences.role_vote_min_support', (string) $min);
        $this->settings->set('hooey-residences.role_vote_require_majority', $majority ? '1' : '0');
        $this->settings->set('hooey-residences.role_election_tag_slug', $slug);
        Audit::log((int) $admin->id, 'role_election_settings', null, null, null,
            ['vote_days' => $days, 'min_support' => $min, 'require_majority' => $majority, 'tag_slug' => $slug]);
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

    /**
     * Committee voting right belongs to owners only (2026-12-28):
     * resident-code members (family/tenant) participate but cannot
     * vote in committee/role elections. Admins keep the right.
     */
    public function isOwner(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return DB::table('hooey_residence_memberships')
            ->where('user_id', $user->id)
            ->where('role', 'owner')
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->exists();
    }

    /** Owner house ids of a user (for one-house-one-vote). */
    public function ownerHouseIds(User $user): array
    {
        return array_map('intval', DB::table('hooey_residence_memberships')
            ->where('user_id', $user->id)
            ->where('role', 'owner')
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->pluck('residence_id')->all());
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
                'application_id' => $latest ? (int) $latest->id : null,
                'discussion_id' => $latest->discussion_id ?? null,
                'vote_ends_at' => $latest->vote_ends_at ?? null,
                'support' => $latest ? $this->voteCounts((int) $latest->id)['support'] : 0,
                'oppose' => $latest ? $this->voteCounts((int) $latest->id)['oppose'] : 0,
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
        if ($role === 'hoa_member' && ! $this->isOwner($user)) {
            throw new \DomainException('业委会成员须为认证业主，住户邀请链接身份不能竞选。');
        }
        if ($this->hasRole($user, $role)) {
            throw new \DomainException('你已拥有该身份。');
        }
        $voting = DB::table('hooey_role_applications')
            ->where('user_id', $user->id)->where('role', $role)
            ->whereIn('status', ['pending', 'voting'])->exists();
        if ($voting) {
            throw new \DomainException('该身份的竞选正在进行中，请到竞选帖查看。');
        }
        $config = $this->electionConfig();
        $tag = Tag::where('slug', $config['tag_slug'])->first();
        if (! $tag) {
            throw new \DomainException('竞选板块未找到，请联系管理员检查后台设置。');
        }
        $scope = $this->liaisonScope($user);
        $endsAt = Carbon::now()->addDays($config['vote_days']);
        $label = self::ROLES[$role][1];
        $name = $user->nickname ?: $user->display_name;

        $applicationId = null;
        $discussion = null;
        DB::transaction(function () use ($user, $role, $scope, $note, $endsAt, $tag, $label, $name, $config, &$applicationId, &$discussion) {
            $applicationId = $this->record($user, $role, 'voting', 'apply', $scope, $note, null, null, $endsAt);
            $discussion = $this->createDiscussion($user, $tag,
                '【'.$label.'竞选】'.$name,
                $this->campaignHtml($label, $name, $scope, $note, $endsAt, $config));
            DB::table('hooey_role_applications')->where('id', $applicationId)
                ->update(['discussion_id' => $discussion->id, 'updated_at' => Carbon::now()]);
        });
        if ($discussion) {
            try {
                resolve(Dispatcher::class)->dispatch(new Started($discussion, $user));
            } catch (\Throwable $e) {
            }
        }
        Audit::log((int) $user->id, 'role_apply_election', (int) $user->id, null, null,
            ['role' => $role, 'application_id' => $applicationId, 'discussion_id' => $discussion?->id]);
        $this->notify($user, $role, 'voting', $discussion ? '/d/'.$discussion->id : null, $user, true);
    }

    /** Pure pass rule, unit-tested. */
    public static function passes(int $support, int $oppose, int $minSupport, bool $requireMajority): bool
    {
        return $support >= $minSupport && (! $requireMajority || $support > $oppose);
    }

    public function voteCounts(int $applicationId): array
    {
        $rows = DB::table('hooey_role_votes')->where('application_id', $applicationId)
            ->selectRaw('choice, COUNT(*) as c')->groupBy('choice')->pluck('c', 'choice');

        return ['support' => (int) ($rows['support'] ?? 0), 'oppose' => (int) ($rows['oppose'] ?? 0)];
    }

    /** One election (by application or discussion) for the vote widget. */
    public function electionFor(User $actor, ?int $applicationId, ?int $discussionId): ?array
    {
        $q = DB::table('hooey_role_applications');
        $app = $applicationId ? $q->where('id', $applicationId)->first()
            : ($discussionId ? $q->where('discussion_id', $discussionId)->orderByDesc('id')->first() : null);
        if (! $app || ! isset(self::ROLES[$app->role])) {
            return null;
        }
        if (! $actor->isAdmin() && ! $this->isCertifiedResident($actor)) {
            return null;
        }
        $candidate = User::find($app->user_id);
        $counts = $this->voteCounts((int) $app->id);
        $houseIds = $this->ownerHouseIds($actor);
        $householdVoters = $houseIds === [] ? [$actor->id] : DB::table('hooey_residence_memberships')
            ->whereIn('residence_id', $houseIds)->where('role', 'owner')->pluck('user_id')->all();
        $myVote = DB::table('hooey_role_votes')
            ->where('application_id', $app->id)->whereIn('user_id', $householdVoters ?: [$actor->id])
            ->orderByDesc('updated_at')->value('choice');

        return [
            'application_id' => (int) $app->id,
            'role' => $app->role,
            'role_label' => self::ROLES[$app->role][1],
            'candidate_id' => (int) $app->user_id,
            'candidate_name' => $candidate ? ($candidate->nickname ?: $candidate->display_name) : '',
            'scope' => $app->scope,
            'status' => $app->status,
            'discussion_id' => $app->discussion_id ? (int) $app->discussion_id : null,
            'vote_ends_at' => $app->vote_ends_at,
            'support' => $counts['support'],
            'oppose' => $counts['oppose'],
            'my_vote' => $myVote,
            'is_candidate' => (int) $actor->id === (int) $app->user_id,
            'can_vote' => $app->status === 'voting' && $this->isOwner($actor)
                && (int) $actor->id !== (int) $app->user_id
                && ($app->vote_ends_at === null || Carbon::parse($app->vote_ends_at)->isFuture()),
            'config' => $this->electionConfig(),
        ];
    }

    /** All elections currently voting (for /my-roles). */
    public function openElections(User $actor): array
    {
        if (! $actor->isAdmin() && ! $this->isCertifiedResident($actor)) {
            return [];
        }
        $ids = DB::table('hooey_role_applications')->where('status', 'voting')
            ->orderBy('vote_ends_at')->pluck('id');

        return array_values(array_filter(array_map(
            fn ($id) => $this->electionFor($actor, (int) $id, null), $ids->all())));
    }

    /** Recent elections incl. published results (for /elections). */
    public function recentElections(User $actor, int $limit = 100): array
    {
        if (! $actor->isAdmin() && ! $this->isCertifiedResident($actor)) {
            return [];
        }
        $ids = DB::table('hooey_role_applications')
            ->whereIn('status', ['voting', 'approved', 'rejected', 'cancelled'])
            ->whereNotNull('discussion_id')
            ->orderByDesc('id')->limit($limit)->pluck('id');

        return array_values(array_filter(array_map(
            fn ($id) => $this->electionFor($actor, (int) $id, null), $ids->all())));
    }

    /** @throws \DomainException */
    public function vote(User $actor, ?int $applicationId, ?int $discussionId, string $choice): array
    {
        if (! in_array($choice, ['support', 'oppose'], true)) {
            throw new \DomainException('投票选项无效。');
        }
        if (! $this->isOwner($actor)) {
            throw new \DomainException('业委会投票权属于业主，住户邀请链接身份没有投票权。');
        }
        $q = DB::table('hooey_role_applications');
        $app = $applicationId ? $q->where('id', $applicationId)->first()
            : ($discussionId ? $q->where('discussion_id', $discussionId)->orderByDesc('id')->first() : null);
        if (! $app) {
            throw new \DomainException('竞选不存在。');
        }
        if ($app->status !== 'voting') {
            throw new \DomainException('该竞选已公布结果，不能再投票。');
        }
        if ($app->vote_ends_at && Carbon::parse($app->vote_ends_at)->isPast()) {
            throw new \DomainException('投票已截止，等待公布结果。');
        }
        if ((int) $actor->id === (int) $app->user_id) {
            throw new \DomainException('申请人不能给自己投票。');
        }
        // One house, one vote: any eligible co-owner may change the
        // household ballot before the deadline; last submission wins.
        $houseIds = $this->ownerHouseIds($actor);
        DB::transaction(function () use ($actor, $app, $choice, $houseIds) {
            if ($houseIds !== []) {
                $coOwners = DB::table('hooey_residence_memberships')
                    ->whereIn('residence_id', $houseIds)
                    ->where('role', 'owner')
                    ->where('user_id', '!=', $actor->id)
                    ->pluck('user_id');
                if ($coOwners->isNotEmpty()) {
                    DB::table('hooey_role_votes')
                        ->where('application_id', $app->id)
                        ->whereIn('user_id', $coOwners->all())->delete();
                }
            }
            DB::table('hooey_role_votes')->updateOrInsert(
                ['application_id' => $app->id, 'user_id' => $actor->id],
                ['choice' => $choice, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]
            );
        });

        return $this->electionFor($actor, (int) $app->id, null);
    }

    /**
     * Close and publish an election. Admins may publish early
     * (截止公布); the daily job publishes expired ones. Passing joins
     * the group; either way the result is replied in the campaign
     * discussion and the applicant is notified.
     */
    public function publish(int $applicationId, ?User $admin): void
    {
        $app = DB::table('hooey_role_applications')->where('id', $applicationId)->first();
        if (! $app || $app->status !== 'voting') {
            throw new \DomainException('竞选不存在或已公布。');
        }
        $user = User::findOrFail($app->user_id);
        $counts = $this->voteCounts($applicationId);
        $config = $this->electionConfig();
        $stillResident = $this->isCertifiedResident($user);
        $passed = $stillResident && self::passes($counts['support'], $counts['oppose'],
            $config['min_support'], $config['require_majority']);
        $label = self::ROLES[$app->role][1] ?? $app->role;
        $resultNote = $passed
            ? '赞成 '.$counts['support'].' 票、反对 '.$counts['oppose'].' 票，达到规则，当选'.$label.'。'
            : '赞成 '.$counts['support'].' 票、反对 '.$counts['oppose'].' 票，未达到规则（赞成至少 '.$config['min_support'].' 票'
                .($config['require_majority'] ? '且赞成多于反对' : '').'），未当选'.$label.'。'
                .($stillResident ? '' : '申请人已不是认证住户。');

        DB::table('hooey_role_applications')->where('id', $applicationId)->update([
            'status' => $passed ? 'approved' : 'rejected',
            'review_note' => $resultNote,
            'reviewer_id' => $admin?->id,
            'published_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        if ($passed) {
            $this->joinGroup($user, $this->groupIdForRole($app->role));
        }
        $this->replyResult($app, $admin, '<p><strong>结果公布</strong></p><p>'.e($resultNote).'</p>');
        Audit::log($admin ? (int) $admin->id : 0, 'role_election_publish', (int) $user->id, null, null,
            ['role' => $app->role, 'application_id' => $applicationId,
             'support' => $counts['support'], 'oppose' => $counts['oppose'], 'passed' => $passed]);
        $this->notify($user, $app->role, $passed ? 'approved' : 'rejected', $resultNote, $admin ?? $user, false);
    }

    /** Admin cancels a voting election for violations (no group). */
    public function cancelElection(int $applicationId, ?string $note, User $admin): void
    {
        $app = DB::table('hooey_role_applications')->where('id', $applicationId)->first();
        if (! $app || $app->status !== 'voting') {
            throw new \DomainException('竞选不存在或已公布。');
        }
        $user = User::findOrFail($app->user_id);
        $reason = $note ?: '管理员取消本次竞选。';
        DB::table('hooey_role_applications')->where('id', $applicationId)->update([
            'status' => 'cancelled',
            'review_note' => $reason,
            'reviewer_id' => $admin->id,
            'published_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        $this->replyResult($app, $admin, '<p><strong>竞选已取消</strong></p><p>'.e($reason).'</p>');
        Audit::log((int) $admin->id, 'role_election_cancel', (int) $user->id, null, null,
            ['role' => $app->role, 'application_id' => $applicationId]);
        $this->notify($user, $app->role, 'cancelled', $reason, $admin, false);
    }

    /** Legacy pending rows can no longer be approved in the backend. */
    public function review(int $applicationId, bool $approve, ?string $reviewNote, User $admin): void
    {
        throw new \DomainException('身份申请走选举流程，不能在后台直接审核通过；请在竞选帖投票，或由管理员公布/取消。');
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
        $scope = $this->liaisonScope($user);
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
     * Daily job: publish expired role elections, expire guest access,
     * drop roles whose holder is no longer a certified resident.
     * Returns [guestsExpired, rolesDropped, electionsPublished].
     */
    public function cleanup(): array
    {
        $now = Carbon::now();
        $published = 0;
        $expiredElections = DB::table('hooey_role_applications')
            ->where('status', 'voting')->whereNotNull('vote_ends_at')
            ->where('vote_ends_at', '<=', $now)->pluck('id');
        foreach ($expiredElections as $eid) {
            try {
                $this->publish((int) $eid, null);
                $published++;
            } catch (\Throwable $e) {
            }
        }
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

        return [$expired, $dropped, $published];
    }

    // ---------------- helpers ----------------


    private function campaignHtml(string $label, string $name, ?string $scope, ?string $note, Carbon $endsAt, array $config): string
    {
        $rule = '赞成至少 '.$config['min_support'].' 票'.($config['require_majority'] ? '且赞成多于反对' : '');
        $html = '<p><strong>'.e($name).' 申请担任'.$label.'</strong></p>';
        if ($scope) {
            $html .= '<p>楼栋单元：'.e($scope).'</p>';
        }
        if ($note) {
            $html .= '<p>申请说明：'.nl2br(e($note)).'</p>';
        }
        $html .= '<p>请业主在本帖投票（支持 / 反对，一户一票，同户业主截止前可改票、以最后提交为准，申请人不投自己；住户邀请链接身份没有投票权）。'
            .'投票截止：'.$endsAt->format('Y-m-d H:i').'。截止或管理员提前公布后在本帖公布结果；'
            .$rule.'则当选并自动加入'.$label.'组。</p>';

        return $html;
    }

    private function createDiscussion(User $actor, Tag $tag, string $title, string $html): Discussion
    {
        $discussion = new Discussion();
        $discussion->title = $title;
        $discussion->user_id = $actor->id;
        $discussion->created_at = Carbon::now();
        $discussion->comment_count = 0;
        $discussion->save();

        $post = new CommentPost();
        $post->discussion_id = $discussion->id;
        $post->user_id = $actor->id;
        $post->content = $html;
        $post->created_at = Carbon::now();
        $post->save();

        $discussion->setFirstPost($post);
        $discussion->setLastPost($post);
        $discussion->refreshCommentCount();
        $discussion->tags()->attach($tag->id);
        $discussion->save();

        return $discussion->fresh();
    }

    private function replyResult(object $app, ?User $admin, string $html): void
    {
        if (empty($app->discussion_id)) {
            return;
        }
        try {
            $discussion = Discussion::find($app->discussion_id);
            if (! $discussion) {
                return;
            }
            $author = $admin;
            if (! $author) {
                $adminId = DB::table('group_user')->where('group_id', 1)->orderBy('user_id')->value('user_id');
                $author = $adminId ? User::find($adminId) : User::find($app->user_id);
            }
            if (! $author) {
                return;
            }
            $post = new CommentPost();
            $post->discussion_id = $discussion->id;
            $post->user_id = $author->id;
            $post->content = $html;
            $post->created_at = Carbon::now();
            $post->save();
            $discussion->setLastPost($post);
            $discussion->refreshCommentCount();
            $discussion->save();
        } catch (\Throwable $e) {
        }
    }

    private function liaisonScope(User $user): ?string
    {
        $house = DB::table('hooey_residence_memberships as m')
            ->join('hooey_residences as r', 'r.id', '=', 'm.residence_id')
            ->where('m.user_id', $user->id)->where('m.status', 'active')
            ->select('r.building', 'r.unit')->first();

        return $house ? trim($house->building.$house->unit) : null;
    }

    private function record(User $user, string $role, string $status, string $source,
        ?string $scope, ?string $note, ?string $reviewNote, ?int $reviewerId, ?Carbon $voteEndsAt = null): int
    {
        return (int) DB::table('hooey_role_applications')->insertGetId([
            'user_id' => $user->id,
            'role' => $role,
            'status' => $status,
            'source' => $source,
            'scope' => $scope,
            'note' => $note,
            'review_note' => $reviewNote,
            'reviewer_id' => $reviewerId,
            'vote_ends_at' => $voteEndsAt,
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
