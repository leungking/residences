<?php

namespace Hooey\Residences;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Single place that turns hooey-residences.group_<key> settings into
 * real group ids. No hardcoded site group ids anywhere else.
 *
 * Resolution order per key:
 *   1. the setting, when set, the group exists, and it is safe
 *      (never Admin=1 / Guest=2);
 *   2. a group whose singular or plural name matches the expected
 *      name(s) for the key (e.g. 认证住户 for resident);
 *   3. null (no group is granted).
 */
class GroupResolver
{
    public const KEYS = ['resident', 'merchant', 'official', 'guest', 'liaison', 'hoa_prep', 'volunteer'];

    /** Expected group names per key, tried in order. */
    public const EXPECTED_NAMES = [
        'resident' => ['认证住户'],
        'merchant' => ['商家'],
        'official' => ['物业服务', '物业', '公务'],
        'guest' => ['临时受邀人员'],
        'liaison' => ['楼栋联络员'],
        'hoa_prep' => ['业委会筹备组'],
        'volunteer' => ['小区志愿者'],
        // Read-only status on /my-roles; membership is synced by the
        // election plugin, never granted here. Not in KEYS, so it
        // does not appear in admin group settings.
        'hoa_member' => ['业委会成员'],
    ];

    /** Groups the coordinator maintains; reported by the self-check. */
    public const EXPECTED_GROUPS = [
        '认证住户', '业委会成员', '楼栋联络员', '业委会筹备组',
        '小区志愿者', '物业服务', '商家', '临时受邀人员',
    ];

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public static function settingKey(string $key): string
    {
        return 'hooey-residences.group_'.$key;
    }

    public function maxMembersPerHouse(): int
    {
        $value = $this->settings->get('hooey-residences.max_members_per_house');

        return $value === null || $value === '' ? 4 : max(0, (int) $value);
    }

    public function allowUnboundInvites(): bool
    {
        return (string) $this->settings->get('hooey-residences.allow_unbound_invites') === '1';
    }

    /**
     * @return array{group_id: int|null, group_name: string|null,
     *               source: string, configured_id: int|null,
     *               unsafe: bool, warning: bool}
     *         source: setting | name | none
     */
    public function resolve(string $key): array
    {
        $configured = (int) ($this->settings->get(self::settingKey($key)) ?: 0);
        $configured = $configured > 0 ? $configured : null;

        if ($configured !== null && ! InviteLogic::isUnsafeGroupId($configured)) {
            $group = Group::find($configured);
            if ($group) {
                return [
                    'group_id' => (int) $group->id,
                    'group_name' => $group->name_singular,
                    'source' => 'setting',
                    'configured_id' => $configured,
                    'unsafe' => false,
                    'warning' => InviteLogic::isWarningGroupId($configured),
                ];
            }
        }

        foreach (self::EXPECTED_NAMES[$key] ?? [] as $name) {
            $group = Group::where('name_singular', $name)
                ->orWhere('name_plural', $name)
                ->first();
            if ($group && ! InviteLogic::isUnsafeGroupId((int) $group->id)) {
                return [
                    'group_id' => (int) $group->id,
                    'group_name' => $group->name_singular,
                    'source' => 'name',
                    'configured_id' => $configured,
                    'unsafe' => $configured !== null && InviteLogic::isUnsafeGroupId($configured),
                    'warning' => InviteLogic::isWarningGroupId((int) $group->id),
                ];
            }
        }

        return [
            'group_id' => null,
            'group_name' => null,
            'source' => 'none',
            'configured_id' => $configured,
            'unsafe' => $configured !== null && InviteLogic::isUnsafeGroupId($configured),
            'warning' => false,
        ];
    }

    public function groupId(string $key): ?int
    {
        return $this->resolve($key)['group_id'];
    }

    public function residentGroupId(): ?int
    {
        return $this->groupId('resident');
    }

    /**
     * Used by Extend\Settings serializeToForum: the callback receives
     * only the raw setting value, so resolve from that value directly.
     */
    public static function resolveResidentIdFromSettingValue(mixed $value): ?int
    {
        $configured = (int) ($value ?: 0);

        if ($configured > 0 && ! InviteLogic::isUnsafeGroupId($configured)
            && Group::where('id', $configured)->exists()) {
            return $configured;
        }

        $group = Group::where('name_singular', '认证住户')
            ->orWhere('name_plural', '认证住户')
            ->first();

        return $group && ! InviteLogic::isUnsafeGroupId((int) $group->id)
            ? (int) $group->id : null;
    }
}
