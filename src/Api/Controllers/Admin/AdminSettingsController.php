<?php

namespace Hooey\Residences\Api\Controllers\Admin;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Hooey\Residences\Audit;
use Hooey\Residences\GroupResolver;
use Hooey\Residences\HouseDispute;
use Hooey\Residences\HouseDisputeLogic;
use Hooey\Residences\HouseDisputeService;
use Hooey\Residences\InviteCode;
use Hooey\Residences\InviteLogic;
use Hooey\Residences\Residence;
use Hooey\Residences\ResidenceCorrection;
use Hooey\Residences\ResidenceMembership;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Group mappings + certification settings, with an embedded
 * self-check. Mapping to Admin(1)/Guest(2) is rejected; Member(3)/
 * Mod(4) mappings save with a warning. A mapping can be cleared by
 * sending null/''/0, in which case name-based resolution applies.
 */
class AdminSettingsController implements RequestHandlerInterface
{
    use RequiresAdmin;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected GroupResolver $groups
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = $this->assertAdmin($request);

        if (strtoupper($request->getMethod()) === 'PATCH') {
            return $this->update($request, (int) $actor->id);
        }

        return new JsonResponse(['data' => $this->payload()]);
    }

    private function payload(array $warnings = []): array
    {
        $data = ['warnings' => $warnings];

        foreach (GroupResolver::KEYS as $key) {
            $resolved = $this->groups->resolve($key);
            $data['group_'.$key] = [
                'group_id' => $resolved['configured_id'],
                'group_name' => $this->groupName($resolved['configured_id']),
                'resolved_group_id' => $resolved['group_id'],
                'resolved_group_name' => $resolved['group_name'],
                'resolved_source' => $resolved['source'],
                'unsafe' => $resolved['unsafe'],
                'warning' => $resolved['warning'],
            ];
        }

        $data['max_members_per_house'] = $this->groups->maxMembersPerHouse();
        $data['allow_unbound_invites'] = $this->groups->allowUnboundInvites();
        $data['house_disputes_enabled'] = HouseDisputeLogic::isEnabledSetting(
            $this->settings->get(HouseDisputeService::SETTING_KEY)
        );
        $data['default_invite_max_uses'] = max(1, min(100, (int) $this->settings->get('hooey-residences.default_invite_max_uses', 1)));
        $data['default_invite_expires_days'] = max(0, min(3650, (int) $this->settings->get('hooey-residences.default_invite_expires_days', 0)));
        $data['self_check'] = $this->selfCheck();

        return $data;
    }

    private function groupName(?int $groupId): ?string
    {
        if ($groupId === null) {
            return null;
        }
        $group = Group::find($groupId);

        return $group ? $group->name_singular : null;
    }

    public function selfCheck(): array
    {
        $warnings = [];
        $resolved = [];

        foreach (GroupResolver::KEYS as $key) {
            $r = $this->groups->resolve($key);
            $resolved[$key] = $r;
            if ($r['unsafe']) {
                $warnings[] = 'group_'.$key.' 映射到了 Admin/Guest，已忽略该映射，请立即修正。';
            }
            if ($r['group_id'] === null) {
                $warnings[] = 'group_'.$key.' 未能解析到任何组（设置为空且找不到同名组），该类邀请不会授予组。';
            } elseif ($r['source'] === 'name') {
                $warnings[] = 'group_'.$key.' 未设置映射，当前按组名解析为「'
                    .$r['group_name'].'」（id '.$r['group_id'].'）。';
            }
            if ($r['warning']) {
                $warnings[] = 'group_'.$key.' 解析为 Member/Mod 组，请确认这不是误配。';
            }
        }

        $existingNames = Group::query()->pluck('name_singular')->all();
        $missingGroups = array_values(array_diff(
            GroupResolver::EXPECTED_GROUPS, $existingNames
        ));
        if ($missingGroups !== []) {
            $warnings[] = '缺少预期用户组：'.implode('、', $missingGroups).'。';
        }

        $unboundActive = InviteCode::query()
            ->whereIn('type', ['owner', 'resident'])
            ->whereNull('assigned_residence_id')
            ->whereNull('revoked_at')
            ->whereColumn('used_count', '<', 'max_uses')
            ->count();
        if ($unboundActive > 0 && ! $this->groups->allowUnboundInvites()) {
            $warnings[] = '有 '.$unboundActive.' 个未绑定房屋的旧业主/住户邀请链接仍未作废；'
                .'当前设置下它们注册时会被拒绝，建议作废或开启 allow_unbound_invites。';
        }

        $cap = $this->groups->maxMembersPerHouse();
        $overCapHouses = 0;
        if ($cap > 0) {
            $overCapHouses = ResidenceMembership::query()->active()
                ->selectRaw('residence_id, COUNT(*) as c')
                ->groupBy('residence_id')
                ->havingRaw('COUNT(*) > ?', [$cap])
                ->get()->count();
            if ($overCapHouses > 0) {
                $warnings[] = '有 '.$overCapHouses.' 套房屋的活跃认证人数超过上限 '.$cap.'。';
            }
        }

        return [
            'resolved_groups' => $resolved,
            'missing_groups' => $missingGroups,
            'warnings' => $warnings,
            'invite_stats' => [
                'total' => InviteCode::count(),
                'bound' => InviteCode::whereNotNull('assigned_residence_id')->count(),
                'unbound_active_resident' => $unboundActive,
                'revoked' => InviteCode::whereNotNull('revoked_at')->count(),
            ],
            'membership_counts' => [
                'total' => ResidenceMembership::count(),
                'active' => ResidenceMembership::query()->active()->count(),
                'houses_with_members' => ResidenceMembership::query()->active()
                    ->distinct()->count('residence_id'),
                'over_cap_houses' => $overCapHouses,
            ],
            'residences_total' => Residence::count(),
            'corrections_pending' => ResidenceCorrection::where('status', 'pending')->count(),
            'house_disputes_pending' => $this->houseDisputesPending(),
            'house_disputes_enabled' => HouseDisputeLogic::isEnabledSetting(
                $this->settings->get(HouseDisputeService::SETTING_KEY)
            ),
            'max_members_per_house' => $cap,
            'allow_unbound_invites' => $this->groups->allowUnboundInvites(),
        ];
    }

    /** Pending 房号异议 count; 0 before the 1.9.0 migration has run. */
    private function houseDisputesPending(): int
    {
        try {
            $schema = \Illuminate\Database\Capsule\Manager::connection()->getSchemaBuilder();
            return $schema->hasTable('hooey_house_disputes')
                ? HouseDispute::where('status', 'pending')->count() : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function update(ServerRequestInterface $request, int $actorId): ResponseInterface
    {
        $input = $this->body($request);
        $warnings = [];
        $changes = [];

        foreach (GroupResolver::KEYS as $key) {
            $field = 'group_'.$key;
            if (! array_key_exists($field, $input)) {
                continue;
            }

            $raw = $input[$field];
            $settingKey = GroupResolver::settingKey($key);
            $old = $this->settings->get($settingKey);

            if ($raw === null || $raw === '' || (int) $raw === 0) {
                $this->settings->set($settingKey, '');
                $changes[$field] = ['from' => $old, 'to' => null];
                continue;
            }

            $groupId = (int) $raw;
            if (InviteLogic::isUnsafeGroupId($groupId)) {
                return $this->error('不能把 '.$field.' 映射到 Admin 或 Guest 组。');
            }
            if (! Group::where('id', $groupId)->exists()) {
                return $this->error('组不存在：'.$field);
            }
            if (InviteLogic::isWarningGroupId($groupId)) {
                $warnings[] = $field.' 映射到了 Member/Mod 组，请确认这不是误配。';
            }

            $this->settings->set($settingKey, (string) $groupId);
            $changes[$field] = ['from' => $old, 'to' => $groupId];
        }

        if (array_key_exists('max_members_per_house', $input)) {
            $cap = (int) $input['max_members_per_house'];
            if ($cap < 0 || $cap > 100) {
                return $this->error('每户认证人数上限须在 0-100 之间（0 为不限）。');
            }
            $old = $this->settings->get('hooey-residences.max_members_per_house');
            $this->settings->set('hooey-residences.max_members_per_house', (string) $cap);
            $changes['max_members_per_house'] = ['from' => $old, 'to' => $cap];
        }

        if (array_key_exists('allow_unbound_invites', $input)) {
            $allow = ! empty($input['allow_unbound_invites']);
            $old = $this->settings->get('hooey-residences.allow_unbound_invites');
            $this->settings->set('hooey-residences.allow_unbound_invites', $allow ? '1' : '0');
            $changes['allow_unbound_invites'] = ['from' => $old, 'to' => $allow];
            if ($allow) {
                $warnings[] = '已允许未绑定房屋的旧邀请链接注册选房，这会降低认证可信度。';
            }
        }

        if (array_key_exists('house_disputes_enabled', $input)) {
            $enabled = ! empty($input['house_disputes_enabled']);
            $old = $this->settings->get(HouseDisputeService::SETTING_KEY);
            $this->settings->set(HouseDisputeService::SETTING_KEY, $enabled ? '1' : '0');
            $changes['house_disputes_enabled'] = ['from' => $old, 'to' => $enabled];
        }

        foreach (['default_invite_max_uses' => [1, 100], 'default_invite_expires_days' => [0, 3650]] as $field => [$min, $max]) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = (int) $input[$field];
            if ($value < $min || $value > $max) {
                return $this->error($field.' 须在 '.$min.'-'.$max.' 之间。');
            }
            $old = $this->settings->get('hooey-residences.'.$field);
            $this->settings->set('hooey-residences.'.$field, (string) $value);
            $changes[$field] = ['from' => $old, 'to' => $value];
        }


        if ($changes !== []) {
            Audit::log($actorId, 'settings_change', null, null, null, $changes);
        }

        return new JsonResponse(['data' => $this->payload($warnings)]);
    }
}
