<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_invite_redemptions', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('invite_code_id')->unsigned();
    $table->integer('user_id')->unsigned();
    $table->integer('residence_id')->unsigned()->nullable();
    $table->timestamps();
    $table->foreign('invite_code_id')->references('id')->on('hooey_invite_codes')->onDelete('cascade');
    $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
    $table->foreign('residence_id')->references('id')->on('hooey_residences')->onDelete('set null');
});
