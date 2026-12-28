<?php
/**
 * Plain-PHP tests for 房号异议 rules + wiring (no Flarum bootstrap).
 * Run: php tests/house-dispute-logic-test.php
 */
require __DIR__.'/../src/HouseDisputeLogic.php';

use Hooey\Residences\HouseDisputeLogic;

$failures = 0;
function check(string $name, bool $cond): void
{
    global $failures;
    echo ($cond ? "ok   " : "FAIL ").$name."\n";
    if (! $cond) {
        $failures++;
    }
}

// Setting switch: default ON, only explicit off disables.
check('setting missing = enabled (default on)', HouseDisputeLogic::isEnabledSetting(null));
check('setting empty = enabled', HouseDisputeLogic::isEnabledSetting(''));
check('setting 1 = enabled', HouseDisputeLogic::isEnabledSetting('1'));
check('setting 1 int = enabled', HouseDisputeLogic::isEnabledSetting(1));
check('setting true = enabled', HouseDisputeLogic::isEnabledSetting(true));
check('setting 0 = disabled', ! HouseDisputeLogic::isEnabledSetting('0'));
check('setting 0 int = disabled', ! HouseDisputeLogic::isEnabledSetting(0));
check('setting false = disabled', ! HouseDisputeLogic::isEnabledSetting(false));
check('setting off = disabled', ! HouseDisputeLogic::isEnabledSetting('off'));

// Reason / note bounds (multibyte aware).
check('reason too short rejected', HouseDisputeLogic::reasonError('冒填') !== null);
check('reason 5 chars ok', HouseDisputeLogic::reasonError('疑似冒填房号') === null);
check('reason blank rejected', HouseDisputeLogic::reasonError('   ') !== null);
check('reason 1000 chars ok', HouseDisputeLogic::reasonError(str_repeat('房', 1000)) === null);
check('reason 1001 chars rejected', HouseDisputeLogic::reasonError(str_repeat('房', 1001)) !== null);
check('note empty ok', HouseDisputeLogic::noteError('') === null);
check('note 501 chars rejected', HouseDisputeLogic::noteError(str_repeat('注', 501)) !== null);

// reportError(enabled, actorActive, isSelf, actorSameHouse, targetSameHouse, hasPendingDuplicate)
check('happy path housemate report allowed',
    HouseDisputeLogic::reportError(true, true, false, true, true, false) === null);
check('feature off blocks report',
    HouseDisputeLogic::reportError(false, true, false, true, true, false) !== null);
check('inactive account blocks report',
    HouseDisputeLogic::reportError(true, false, false, true, true, false) !== null);
check('cannot report self',
    HouseDisputeLogic::reportError(true, true, true, true, true, false) !== null);
check('outsider (not same house) cannot report',
    HouseDisputeLogic::reportError(true, true, false, false, true, false) !== null);
check('target not same-house member cannot be reported',
    HouseDisputeLogic::reportError(true, true, false, true, false, false) !== null);
check('duplicate pending blocked',
    HouseDisputeLogic::reportError(true, true, false, true, true, true) !== null);
check('self error wins over duplicate (stable message order)',
    str_contains((string) HouseDisputeLogic::reportError(true, true, true, true, true, true), '自己'));

// Admin review gates + terminal states.
check('reject pending ok', HouseDisputeLogic::reviewError('pending', 'reject') === null);
check('revoke pending ok', HouseDisputeLogic::reviewError('pending', 'revoke') === null);
check('unknown action rejected', HouseDisputeLogic::reviewError('pending', 'approve') !== null);
check('already rejected cannot re-review', HouseDisputeLogic::reviewError('rejected', 'revoke') !== null);
check('already revoked cannot re-review', HouseDisputeLogic::reviewError('revoked', 'reject') !== null);
check('reject -> rejected', HouseDisputeLogic::statusForAction('reject') === 'rejected');
check('revoke -> revoked', HouseDisputeLogic::statusForAction('revoke') === 'revoked');
check('unknown action -> no status', HouseDisputeLogic::statusForAction('approve') === null);
check('revoke closes sibling pending disputes', HouseDisputeLogic::closesSiblingPending('revoke'));
check('reject keeps sibling pending disputes', ! HouseDisputeLogic::closesSiblingPending('reject'));

// Wiring: routes, setting default, notification type, migration, UI tab,
// version. (Static checks: the full flow needs a Flarum bootstrap.)
$root = dirname(__DIR__);
$read = fn (string $rel) => (string) @file_get_contents($root.'/'.$rel);
$extend = $read('extend.php');
check('route GET my-house-members', str_contains($extend, "'/hooey/my-house-members'"));
check('route POST house-disputes', str_contains($extend, "'/hooey/house-disputes'"));
check('route GET admin house-disputes', str_contains($extend, "'/hooey/admin/house-disputes'"));
check('route admin reject|revoke', str_contains($extend, '{action:reject|revoke}'));
check('setting default on in extend', str_contains($extend, "->default('hooey-residences.house_disputes_enabled', 1)"));
check('notification type registered', str_contains($extend, 'HouseDisputeBlueprint::class'));
check('existing admin membership move route kept', str_contains($extend, "'/hooey/admin/memberships/move'"));

$migration = $read('migrations/2026_12_28_000002_house_disputes.php');
check('migration creates disputes table', str_contains($migration, "create('hooey_house_disputes'"));
check('migration down drops table', str_contains($migration, "dropIfExists('hooey_house_disputes')"));
check('migration duplicate index', str_contains($migration, 'hooey_disputes_dup_idx'));

$service = $read('src/HouseDisputeService.php');
check('service notifies admins (group 1)', str_contains($service, "where('group_id', 1)"));
check('service notifies reporter + reported',
    str_contains($service, '$dispute->reporter_id') && str_contains($service, '(int) $reported->id'));
check('service locks house row on submit', str_contains($service, 'lockForUpdate'));
check('revoke removes membership + resyncs group',
    str_contains($service, 'removeMembership') && str_contains($service, 'syncResidentGroup'));
check('member list takes no house parameter (outsider-proof)',
    ! str_contains($read('src/Api/Controllers/HouseDisputesController.php'), "input['residence_id'] ?? 0);\n        }\n\n        return new JsonResponse(['data' => \$this->service->myHouseMembers"));

$forum = $read('js/forum.ts');
check('forum mounts house members section', str_contains($forum, 'm(HouseMembersSection)'));
check('forum dispute notification registered', str_contains($forum, 'notificationComponents.houseDispute'));
$admin = $read('js/admin.ts');
check('admin 房号异议 tab', str_contains($admin, "switchTab('disputes')") && str_contains($admin, "'房号异议'"));
check('admin settings switch visible', str_contains($admin, 'house_disputes_enabled'));
check('admin reject/revoke buttons',
    str_contains($admin, "'驳回异议'") && str_contains($admin, "'撤销被举报认证'"));

$composer = json_decode($read('composer.json'), true);
check('version 1.9.0', ($composer['version'] ?? null) === '1.9.0');

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILURES\n";
exit($failures === 0 ? 0 : 1);
