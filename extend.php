<?php

use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\User\Event\Registered;
use Flarum\User\Event\Saving;
use Hooey\Residences\Api\Controllers\Admin\AdminInviteGenerateController;
use Hooey\Residences\Api\Controllers\Admin\AdminInviteRevokeController;
use Hooey\Residences\Api\Controllers\Admin\AdminInvitesController;
use Hooey\Residences\Api\Controllers\Admin\AdminResidenceBindController;
use Hooey\Residences\Api\Controllers\Admin\AdminResidencesController;
use Hooey\Residences\Api\Controllers\Admin\AdminSettingsController;
use Hooey\Residences\Api\Controllers\MyResidencesController;
use Hooey\Residences\Api\Controllers\SearchResidencesController;
use Hooey\Residences\Console\GenerateInvitesCommand;
use Hooey\Residences\Console\ImportHousesCommand;
use Hooey\Residences\Listeners\FulfillInviteOnRegistered;
use Hooey\Residences\Listeners\ValidateInviteOnSaving;
use Hooey\Residences\VerifiedResident;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->route('/my-houses', 'hooey.my-houses'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js'),

    (new Extend\Routes('api'))
        ->get('/hooey/my-residences', 'hooey.my-residences', MyResidencesController::class)
        ->get('/hooey/residences/search', 'hooey.residences.search', SearchResidencesController::class)
        ->get('/hooey/admin/residences', 'hooey.admin.residences', AdminResidencesController::class)
        ->post('/hooey/admin/residences', 'hooey.admin.residences.store', AdminResidencesController::class)
        ->patch('/hooey/admin/residences/{id}', 'hooey.admin.residences.update', AdminResidencesController::class)
        ->delete('/hooey/admin/residences/{id}', 'hooey.admin.residences.delete', AdminResidencesController::class)
        ->post('/hooey/admin/residences/{id}/bind', 'hooey.admin.residences.bind', AdminResidenceBindController::class)
        ->delete('/hooey/admin/residences/{id}/bind/{userId}', 'hooey.admin.residences.unbind', AdminResidenceBindController::class)
        ->get('/hooey/admin/invites', 'hooey.admin.invites', AdminInvitesController::class)
        ->post('/hooey/admin/invites', 'hooey.admin.invites.generate', AdminInviteGenerateController::class)
        ->post('/hooey/admin/invites/{id}/revoke', 'hooey.admin.invites.revoke', AdminInviteRevokeController::class)
        ->get('/hooey/admin/settings', 'hooey.admin.settings', AdminSettingsController::class)
        ->patch('/hooey/admin/settings', 'hooey.admin.settings.update', AdminSettingsController::class),

    (new Extend\Console())
        ->command(ImportHousesCommand::class)
        ->command(GenerateInvitesCommand::class),

    (new Extend\Event())
        ->listen(Saving::class, ValidateInviteOnSaving::class)
        ->listen(Registered::class, FulfillInviteOnRegistered::class),

    // Declare the registration-only attributes so the API accepts them.
    // They are input-only (never serialized) and never written to the
    // users table; the Saving listener reads them from the raw request.
    (new Extend\ApiResource(UserResource::class))
        ->fields(function () {
            return [
                Schema\Str::make('invite_code')
                    ->writable(function () { return true; })
                    ->visible(function () { return false; })
                    ->set(function () {}),
                Schema\Integer::make('residence_id')
                    ->writable(function () { return true; })
                    ->visible(function () { return false; })
                    ->set(function () {}),
                // Read-only certification flag: true when the user holds
                // at least one residence membership. Boolean only, never
                // a house number, so it is safe to show publicly as a
                // "verified resident" badge.
                Schema\Boolean::make('is_verified_resident')
                    ->get(function (\Flarum\User\User $user) {
                        return VerifiedResident::isVerified($user->id);
                    }),
            ];
        }),
];
