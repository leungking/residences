<?php
use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
return Migration::createTable('hooey_dating_privacy', function (Blueprint $table) {
    $table->increments('id');
    $table->integer('discussion_id')->unsigned();
    $table->string('visibility', 20)->default('certified');
    $table->boolean('show_contact')->default(false);
    $table->string('contact', 200)->nullable();
    $table->timestamps();
    $table->unique('discussion_id', 'hooey_dating_privacy_discussion_unique');
    $table->foreign('discussion_id')->references('id')->on('discussions')->onDelete('cascade');
});
