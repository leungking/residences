<?php

use Flarum\Api\Context;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Hooey\Residences\Access\ScopeDatingDiscussionVisibility;
use Hooey\Residences\Access\ScopeDatingPostVisibility;
use Hooey\Residences\Api\Controllers\DatingPrivacyController;
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\User\User;
use Flarum\User\Event\Registered;
use Flarum\User\Event\Saving;
use Hooey\Residences\Api\Controllers\Admin\AdminInviteGenerateController;
use Hooey\Residences\Api\Controllers\Admin\AdminInviteRevokeController;
use Hooey\Residences\Api\Controllers\Admin\AdminInvitesController;
use Hooey\Residences\Api\Controllers\Admin\AdminResidenceBindController;
use Hooey\Residences\Api\Controllers\Admin\AdminResidenceCorrectionsController;
use Hooey\Residences\Api\Controllers\Admin\AdminResidencesController;
use Hooey\Residences\Api\Controllers\Admin\AdminSelfCheckController;
use Hooey\Residences\Api\Controllers\Admin\AdminSettingsController;
use Hooey\Residences\Api\Controllers\MyResidencesController;
use Hooey\Residences\Api\Controllers\ResidenceCorrectionsController;
use Hooey\Residences\Api\Controllers\SearchResidencesController;
use Hooey\Residences\Api\Controllers\HouseCandidatesController;
use Hooey\Residences\Api\Controllers\HouseLoginController;
use Hooey\Residences\Api\Controllers\NicknameLoginController;
use Hooey\Residences\Api\Controllers\InviteLookupController;
use Hooey\Residences\Console\GenerateInvitesCommand;
use Hooey\Residences\Console\ImportHousesCommand;
use Hooey\Residences\DisplayNameLabel;
use Hooey\Residences\GroupResolver;
use Hooey\Residences\Listeners\FulfillInviteOnRegistered;
use Hooey\Residences\Listeners\ValidateInviteOnSaving;
use Hooey\Residences\VerifiedResident;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/less/forum.less')
        ->route('/my-houses', 'hooey.my-houses'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    (new Extend\Locales(__DIR__.'/locale')),

    (new Extend\Settings())
        ->default('hooey-residences.group_resident', '')
        ->default('hooey-residences.group_merchant', '')
        ->default('hooey-residences.group_official', '')
        ->default('hooey-residences.max_members_per_house', 4)
        ->default('hooey-residences.allow_unbound_invites', 0)
        ->default('hooey-residences.default_invite_max_uses', 1)
        ->default('hooey-residences.default_invite_expires_days', 0)
        ->default('hooey-residences.dating_privacy_enabled', '1')
        ->default('hooey-residences.dating_tag_slug', 'dating')
        // Resolved resident group id for the forum badge dedupe, so
        // JS never hardcodes a site group id. Falls back to the group
        // named 认证住户 when the setting is unset/unsafe/missing.
        ->serializeToForum(
            'hooeyResidencesResidentGroupId',
            'hooey-residences.group_resident',
            fn ($value) => GroupResolver::resolveResidentIdFromSettingValue($value)
        ),

    (new Extend\Routes('api'))
        ->get('/hooey/my-residences', 'hooey.my-residences', MyResidencesController::class)
        ->get('/hooey/dating-privacy/status', 'hooey.dating-privacy.status', DatingPrivacyController::class)
        ->get('/hooey/dating-privacy/mine', 'hooey.dating-privacy.mine', DatingPrivacyController::class)
        ->get('/hooey/dating-privacy/{id:\d+}', 'hooey.dating-privacy.show', DatingPrivacyController::class)
        ->post('/hooey/dating-privacy/{id:\d+}', 'hooey.dating-privacy.update', DatingPrivacyController::class)
        ->get('/hooey/residences/search', 'hooey.residences.search', SearchResidencesController::class)
        ->post('/hooey/invite/lookup', 'hooey.invite.lookup', InviteLookupController::class)
        ->post('/hooey/house-login', 'hooey.house-login', HouseLoginController::class)
        ->post('/hooey/house-candidates', 'hooey.house-candidates', HouseCandidatesController::class)
        ->post('/hooey/nickname-login', 'hooey.nickname-login', NicknameLoginController::class)
        ->post('/hooey/residence-corrections', 'hooey.residence-corrections.store', ResidenceCorrectionsController::class)
        ->get('/hooey/my-residence-corrections', 'hooey.my-residence-corrections', ResidenceCorrectionsController::class)
        ->get('/hooey/admin/residences', 'hooey.admin.residences', AdminResidencesController::class)
        ->post('/hooey/admin/residences', 'hooey.admin.residences.store', AdminResidencesController::class)
        ->patch('/hooey/admin/residences/{id}', 'hooey.admin.residences.update', AdminResidencesController::class)
        ->delete('/hooey/admin/residences/{id}', 'hooey.admin.residences.delete', AdminResidencesController::class)
        ->post('/hooey/admin/residences/{id}/bind', 'hooey.admin.residences.bind', AdminResidenceBindController::class)
        ->delete('/hooey/admin/residences/{id}/bind/{userId}', 'hooey.admin.residences.unbind', AdminResidenceBindController::class)
        ->get('/hooey/admin/residences/self-check', 'hooey.admin.residences.self-check', AdminSelfCheckController::class)
        ->get('/hooey/admin/invites', 'hooey.admin.invites', AdminInvitesController::class)
        ->post('/hooey/admin/invites', 'hooey.admin.invites.generate', AdminInviteGenerateController::class)
        ->post('/hooey/admin/invites/{id}/revoke', 'hooey.admin.invites.revoke', AdminInviteRevokeController::class)
        ->get('/hooey/admin/residence-corrections', 'hooey.admin.residence-corrections', AdminResidenceCorrectionsController::class)
        ->post('/hooey/admin/residence-corrections/{id}/{action:approve|reject}', 'hooey.admin.residence-corrections.review', AdminResidenceCorrectionsController::class)
        ->get('/hooey/admin/settings', 'hooey.admin.settings', AdminSettingsController::class)
        ->patch('/hooey/admin/settings', 'hooey.admin.settings.update', AdminSettingsController::class),

    // Closures, not class-strings: core wraps class-string scopers in
    // a by-reference variadic closure, which fatals when a caller
    // passes a literal ability (Post::whereVisibleToInDiscussion).
    (new Extend\ModelVisibility(Discussion::class))
        ->scopeAll(function ($actor, $query, $ability = 'view') {
            resolve(ScopeDatingDiscussionVisibility::class)($actor, $query, $ability);
        }),

    (new Extend\ModelVisibility(Post::class))
        ->scopeAll(function ($actor, $query, $ability = 'view') {
            resolve(ScopeDatingPostVisibility::class)($actor, $query, $ability);
        }),

    (new Extend\Console())
        ->command(ImportHousesCommand::class)
        ->command(GenerateInvitesCommand::class),

    (new Extend\Event())
        ->listen(Saving::class, ValidateInviteOnSaving::class)
        ->listen(Registered::class, FulfillInviteOnRegistered::class),

    // Registration-only attributes: input-only, never serialized,
    // never written to the users table; the Saving listener reads
    // them from the raw request data.
    (new Extend\ApiResource(UserResource::class))
        ->fields(function () {
            return [
                Schema\Str::make('invite_code')
                    ->description('Invite code required for self-registration (write-only).')
                    ->writable(function () { return true; })
                    ->visible(function () { return false; })
                    ->set(function () {}),
                Schema\Integer::make('residence_id')
                    ->description('Residence being certified; must match the invite code\'s bound residence (write-only).')
                    ->writable(function () { return true; })
                    ->visible(function () { return false; })
                    ->set(function () {}),
                // Certification status is for logged-in viewers only:
                // guests see nickname/username alone, with no room
                // number and no verified/unverified marker in the API.
                Schema\Boolean::make('is_verified_resident')
                    ->description('True when the user holds at least one active residence certification. Logged-in viewers only.')
                    ->visible(function (User $user, Context $context) {
                        return !$context->getActor()->isGuest();
                    })
                    ->get(function (User $user) {
                        return VerifiedResident::isVerified((int) $user->id);
                    }),
            ];
        })
        // Display names depend on the viewer (user instruction
        // 2026-12-21): guests see nickname/username only; logged-in
        // viewers see "41栋四单元401 · 张三" for certified residents
        // and "张三 · 未认证" for users without a certified house.
        // Username/slug are untouched, so profile links and
        // @mentions keep working.
        ->field('displayName', function ($field) {
            return $field->get(function (User $user, Context $context) {
                $name = $user->display_name;
                // Random backend usernames are never shown: until a
                // nickname is set, the resident appears as 新邻居 and
                // is guided to set one after login.
                if (empty($user->nickname) && preg_match('/^user_[0-9a-f]{8}$/', (string) $user->username)) {
                    $name = '新邻居';
                }
                if ($context->getActor()->isGuest() || $user->isAdmin()) {
                    // Admins are exempt from the 未认证 suffix
                    // (user instruction 2026-12-21).
                    return $name;
                }
                $label = DisplayNameLabel::forUser((int) $user->id);

                return $label !== null ? $label.' · '.$name : $name.' · 未认证';
            });
        }),
];
