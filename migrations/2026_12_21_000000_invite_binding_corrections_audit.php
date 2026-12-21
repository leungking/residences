<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * 1.1.0: invite codes bound to a residence, hashed at rest,
 * membership role/status, correction requests, audit trail.
 * Additive only: the 2,480 housing rows and existing memberships /
 * redemptions are preserved. Existing plaintext codes are hashed in
 * place (their plaintext keeps working for registrants; admins see
 * only the masked hint from now on).
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasColumn('hooey_invite_codes', 'assigned_residence_id')) {
            $schema->table('hooey_invite_codes', function (Blueprint $table) {
                $table->integer('assigned_residence_id')->unsigned()->nullable();
                $table->integer('created_by')->unsigned()->nullable();
                $table->string('batch_label', 100)->nullable();
                $table->string('code_hint', 16)->nullable();
                $table->index('assigned_residence_id', 'hooey_invites_residence_idx');
                $table->index('created_by', 'hooey_invites_creator_idx');
            });
        }

        // Hash legacy plaintext codes at rest.
        $connection = $schema->getConnection();
        $rows = $connection->table('hooey_invite_codes')
            ->select('id', 'code', 'code_hint')->get();
        foreach ($rows as $row) {
            if (preg_match('/^[0-9a-f]{64}$/', (string) $row->code)) {
                continue;
            }
            $plain = strtoupper(trim((string) $row->code));
            $connection->table('hooey_invite_codes')->where('id', $row->id)->update([
                'code' => hash('sha256', $plain),
                'code_hint' => $row->code_hint
                    ?: (strlen($plain) > 4
                        ? substr($plain, 0, 2).'••••'.substr($plain, -2)
                        : '••••'),
            ]);
        }

        if (! $schema->hasColumn('hooey_residence_memberships', 'role')) {
            $schema->table('hooey_residence_memberships', function (Blueprint $table) {
                $table->string('role', 20)->default('owner');
                $table->string('status', 20)->default('active');
                $table->integer('approved_by')->unsigned()->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->index(['residence_id', 'status'], 'hooey_membership_house_status_idx');
            });
        }
        // Unique (user_id, residence_id) already exists from
        // 2026_10_26_000001; duplicate memberships stay impossible.

        if (! $schema->hasTable('hooey_residence_corrections')) {
            $schema->create('hooey_residence_corrections', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('user_id')->unsigned();
                $table->integer('current_residence_id')->unsigned()->nullable();
                $table->integer('requested_residence_id')->unsigned();
                $table->text('reason');
                $table->string('status', 20)->default('pending');
                $table->integer('reviewed_by')->unsigned()->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_note', 500)->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at'], 'hooey_corrections_status_idx');
                $table->index('user_id', 'hooey_corrections_user_idx');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->foreign('current_residence_id')->references('id')
                    ->on('hooey_residences')->onDelete('set null');
                $table->foreign('requested_residence_id')->references('id')
                    ->on('hooey_residences')->onDelete('cascade');
            });
        }

        if (! $schema->hasTable('hooey_residence_audit_log')) {
            $schema->create('hooey_residence_audit_log', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('actor_id')->unsigned()->nullable();
                $table->string('action', 50);
                $table->integer('target_user_id')->unsigned()->nullable();
                $table->integer('residence_id')->unsigned()->nullable();
                $table->integer('invite_id')->unsigned()->nullable();
                $table->text('detail')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['action', 'created_at'], 'hooey_audit_action_idx');
                $table->index('target_user_id', 'hooey_audit_target_idx');
                $table->index('residence_id', 'hooey_audit_residence_idx');
            });
        }
    },
    'down' => function (Builder $schema) {
        // NOTE: hashed invite codes cannot be un-hashed; rolling back
        // keeps the hashes, so pre-1.1.0 code (plaintext lookup) would
        // no longer match them. Reissue codes after a rollback.
        $schema->dropIfExists('hooey_residence_audit_log');
        $schema->dropIfExists('hooey_residence_corrections');

        if ($schema->hasColumn('hooey_residence_memberships', 'role')) {
            $schema->table('hooey_residence_memberships', function (Blueprint $table) {
                $table->dropIndex('hooey_membership_house_status_idx');
                $table->dropColumn(['role', 'status', 'approved_by', 'approved_at', 'expires_at']);
            });
        }

        if ($schema->hasColumn('hooey_invite_codes', 'assigned_residence_id')) {
            $schema->table('hooey_invite_codes', function (Blueprint $table) {
                $table->dropIndex('hooey_invites_residence_idx');
                $table->dropIndex('hooey_invites_creator_idx');
                $table->dropColumn(['assigned_residence_id', 'created_by', 'batch_label', 'code_hint']);
            });
        }
    },
];
