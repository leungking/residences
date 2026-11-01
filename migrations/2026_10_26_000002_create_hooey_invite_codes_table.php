<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_invite_codes', function (Blueprint $table) {
    $table->increments('id');
    $table->string('code', 64)->unique();
    $table->string('type', 20);
    $table->integer('max_uses')->default(1);
    $table->integer('used_count')->default(0);
    $table->timestamp('expires_at')->nullable();
    $table->timestamps();
});
