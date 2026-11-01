<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('hooey_residences', function (Blueprint $table) {
    $table->increments('id');
    $table->string('community', 100);
    $table->string('building', 50);
    $table->string('unit', 50);
    $table->string('room_no', 50);
    $table->string('layout_name', 50)->nullable();
    $table->decimal('forecast_area', 10, 2)->nullable();
    $table->decimal('inner_area', 10, 2)->nullable();
    $table->decimal('shared_area', 10, 2)->nullable();
    $table->decimal('unit_price', 12, 4)->nullable();
    $table->decimal('sale_total_price', 14, 2)->nullable();
    $table->string('remark', 500)->nullable();
    $table->timestamps();
    $table->unique(['community', 'building', 'unit', 'room_no'], 'hooey_residences_unique');
});
