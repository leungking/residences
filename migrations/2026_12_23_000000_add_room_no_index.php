<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * House-candidate lookup by bare room number: index room_no so the
 * login lookup never scans the housing table.
 */
return [
    'up' => function (Builder $schema) {
        $schema->table('hooey_residences', function (Blueprint $table) {
            $table->index('room_no', 'hooey_residences_room_no_idx');
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('hooey_residences', function (Blueprint $table) {
            $table->dropIndex('hooey_residences_room_no_idx');
        });
    },
];
