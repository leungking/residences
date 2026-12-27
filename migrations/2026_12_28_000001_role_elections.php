<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Role elections: applying for 楼栋联络员 / 业委会筹备组 / 小区志愿者 /
 * 业委会成员 opens a campaign discussion in the committee-prep board;
 * certified residents vote support/oppose in that discussion and the
 * result is published there. No backend approve-to-join any more.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasColumn('hooey_role_applications', 'discussion_id')) {
            $schema->table('hooey_role_applications', function (Blueprint $table) {
                $table->unsignedInteger('discussion_id')->nullable()->index();
                $table->dateTime('vote_ends_at')->nullable();
                $table->dateTime('published_at')->nullable();
            });
        }
        if (! $schema->hasTable('hooey_role_votes')) {
            $schema->create('hooey_role_votes', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('application_id')->index();
                $table->unsignedInteger('user_id')->index();
                $table->string('choice', 16); // support|oppose
                $table->timestamps();
                $table->unique(['application_id', 'user_id']);
            });
        }
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('hooey_role_votes');
        if ($schema->hasColumn('hooey_role_applications', 'discussion_id')) {
            $schema->table('hooey_role_applications', function (Blueprint $table) {
                $table->dropColumn(['discussion_id', 'vote_ends_at', 'published_at']);
            });
        }
    },
];
