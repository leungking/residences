<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_residence_memberships', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('user_id')->unsigned();
    $table->integer('residence_id')->unsigned();
    $table->timestamps();
    $table->unique(['user_id', 'residence_id'], 'hooey_membership_unique');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('residence_id')->references('id')->on('hooey_residences')->onDelete('cascade');
});
