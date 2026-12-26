<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateActivityLogsTable extends Migration
{
    /**
     * Run the migrations. The table says who did what to which record of a clinic, and has no column for patient data.
     * There are no foreign keys, because an entry stays when its record or its user is deleted.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('actor_user_id');
            $table->string('action', 50);
            $table->string('route_name')->nullable();
            $table->string('method', 10);
            $table->string('entity_type', 50);
            $table->unsignedBigInteger('entity_id');
            // Without a default value, MariaDB 10.4 changes the first timestamp of a table with every update of the row
            $table->timestamp('created_at')->useCurrent();
            $table->index(['clinic_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('activity_logs');
    }
}
