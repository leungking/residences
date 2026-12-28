<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Additional resident roles (楼栋联络员/业委会筹备组/小区志愿者) are
 * attachments on top of 认证住户, never a registration identity:
 * applications/appointments are recorded in hooey_role_applications.
 * 临时受邀人员 enter only through a 限时邀请链接 (invite type guest) and
 * their access window lives in hooey_guest_access; expiry removes
 * the group automatically.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasColumn('hooey_invite_codes', 'access_days')) {
            $schema->table('hooey_invite_codes', function (Blueprint $table) {
                $table->unsignedSmallInteger('access_days')->nullable();
            });
        }
        if (! $schema->hasTable('hooey_role_applications')) {
            $schema->create('hooey_role_applications', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('user_id')->index();
                $table->string('role', 32)->index();
                $table->string('status', 16)->index(); // pending|approved|rejected|revoked
                $table->string('source', 16)->default('apply'); // apply|appoint|system
                $table->string('scope', 64)->nullable();
                $table->text('note')->nullable();
                $table->text('review_note')->nullable();
                $table->unsignedInteger('reviewer_id')->nullable();
                $table->timestamps();
            });
        }
        if (! $schema->hasTable('hooey_guest_access')) {
            $schema->create('hooey_guest_access', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('user_id')->unique();
                $table->unsignedInteger('invite_code_id')->nullable();
                $table->string('status', 16)->default('active')->index(); // active|expired|revoked
                $table->dateTime('expires_at');
                $table->timestamps();
            });
        }
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('hooey_guest_access');
        $schema->dropIfExists('hooey_role_applications');
        if ($schema->hasColumn('hooey_invite_codes', 'access_days')) {
            $schema->table('hooey_invite_codes', function (Blueprint $table) {
                $table->dropColumn('access_days');
            });
        }
    },
];
