<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * 1.9.0 房号异议: a certified housemate reports another certified
 * account of the same house as 冒填/填错; an admin rejects the dispute
 * or revokes the reported certification. Additive only. Foreign keys
 * SET NULL (with name/house snapshots on the row) so the handling
 * record survives membership/account removal.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('hooey_house_disputes')) {
            $schema->create('hooey_house_disputes', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('residence_id')->unsigned()->nullable();
                $table->integer('reporter_id')->unsigned()->nullable();
                $table->integer('reported_user_id')->unsigned()->nullable();
                $table->string('reporter_name', 100)->nullable();
                $table->string('reported_name', 100)->nullable();
                $table->string('house_label', 100)->nullable();
                $table->string('reported_role', 20)->nullable();
                $table->text('reason');
                $table->string('status', 20)->default('pending');
                $table->integer('reviewed_by')->unsigned()->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at'], 'hooey_disputes_status_idx');
                $table->index(['reporter_id', 'reported_user_id', 'residence_id', 'status'], 'hooey_disputes_dup_idx');
                $table->index(['reported_user_id', 'residence_id', 'status'], 'hooey_disputes_target_idx');
                $table->foreign('residence_id')->references('id')
                    ->on('hooey_residences')->onDelete('set null');
                $table->foreign('reporter_id')->references('id')
                    ->on('users')->onDelete('set null');
                $table->foreign('reported_user_id')->references('id')
                    ->on('users')->onDelete('set null');
                $table->foreign('reviewed_by')->references('id')
                    ->on('users')->onDelete('set null');
            });
        }
    },
    'down' => function (Builder $schema) {
        $schema->dropIfExists('hooey_house_disputes');
    },
];
