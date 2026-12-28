<?php
/**
 * Plain-PHP tests for the pure invite logic (no Flarum bootstrap).
 * Run: php tests/invite-logic-test.php
 */
require __DIR__.'/../src/InviteLogic.php';

use Hooey\Residences\InviteLogic;

$failures = 0;
function check(string $name, bool $cond): void
{
    global $failures;
    echo ($cond ? "ok   " : "FAIL ").$name."\n";
    if (! $cond) {
        $failures++;
    }
}

check('hash is sha256 hex', InviteLogic::isHashedCode(InviteLogic::hashCode('ABCD1234EFGH')));
check('hash case-insensitive', InviteLogic::hashCode('abcd1234efgh') === InviteLogic::hashCode('ABCD1234EFGH'));
check('plaintext is not a hash', ! InviteLogic::isHashedCode('ABCD1234EFGH'));
check('mask keeps 2+2', InviteLogic::maskCode('ABCD1234EFGH') === 'AB••••GH');

check('admin unsafe', InviteLogic::isUnsafeGroupId(1));
check('guest unsafe', InviteLogic::isUnsafeGroupId(2));
check('member warning', InviteLogic::isWarningGroupId(3));
check('resident group safe', ! InviteLogic::isUnsafeGroupId(5) && ! InviteLogic::isWarningGroupId(5));

check('revoked wins', InviteLogic::status(true, 5, 5, true) === 'revoked');
check('exhausted = used', InviteLogic::status(false, 5, 5, true) === 'used');
check('expired before partial', InviteLogic::status(false, 1, 5, true) === 'expired');
check('partial', InviteLogic::status(false, 1, 5, false) === 'partial');
check('unused', InviteLogic::status(false, 0, 5, false) === 'unused');

check('cap reached', InviteLogic::capReached(4, 4));
check('cap not reached', ! InviteLogic::capReached(3, 4));
check('cap 0 = unlimited', ! InviteLogic::capReached(999, 0));

$r = InviteLogic::resolveResidence(42, null, true, false);
check('bound, no choice -> assigned', $r['ok'] && $r['residence_id'] === 42);
$r = InviteLogic::resolveResidence(42, 42, true, false);
check('bound, matching choice ok', $r['ok'] && $r['residence_id'] === 42);
$r = InviteLogic::resolveResidence(42, 7, true, false);
check('bound, mismatch rejected', ! $r['ok']);
$r = InviteLogic::resolveResidence(null, 7, true, false);
check('unbound legacy rejected by default', ! $r['ok']);
$r = InviteLogic::resolveResidence(null, 7, true, true);
check('unbound legacy allowed when enabled', $r['ok'] && $r['residence_id'] === 7);
$r = InviteLogic::resolveResidence(null, null, true, true);
check('unbound legacy still needs a house', ! $r['ok']);
$r = InviteLogic::resolveResidence(null, null, false, false);
check('merchant/official need no house', $r['ok'] && $r['residence_id'] === null);
$r = InviteLogic::resolveResidence(null, 7, true, false, 'owner');
check('universal owner code picks own room', $r['ok'] && $r['residence_id'] === 7);
$r = InviteLogic::resolveResidence(null, null, true, false, 'owner');
check('universal owner code still needs a room', ! $r['ok']);
$r = InviteLogic::resolveResidence(null, 7, true, false, 'resident');
check('unbound resident code rejected', ! $r['ok']);

$r = InviteLogic::resolveResidence(42, null, false, false, 'merchant');
check('merchant bound legacy ignored', $r['ok'] && $r['residence_id'] === null);
$r = InviteLogic::resolveResidence(42, 7, false, false, 'official');
check('official bound legacy ignored', $r['ok'] && $r['residence_id'] === null);
$r = InviteLogic::resolveResidence(42, null, false, false, 'guest');
check('guest bound legacy ignored', $r['ok'] && $r['residence_id'] === null);
$r = InviteLogic::resolveResidence(42, 7, true, false, 'owner');
check('owner legacy assignment ignored, picks own', $r['ok'] && $r['residence_id'] === 7);
$r = InviteLogic::resolveResidence(42, null, true, false, 'resident');
check('resident bound house wins', $r['ok'] && $r['residence_id'] === 42);

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILURES\n";
exit($failures === 0 ? 0 : 1);
