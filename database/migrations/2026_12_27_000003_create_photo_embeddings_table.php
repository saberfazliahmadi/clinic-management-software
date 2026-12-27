<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The table has what the shape model saw in a photo, one row for each photo. A new check of the
     * photo writes it again, so nothing is lost when the table is dropped. There is no column for a text.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('photo_embeddings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id');
            // Also when the photo is deleted by hand in the database
            $table->foreignId('photo_id')->unique()->constrained('patients_photos', 'patients_photos_id')->cascadeOnDelete();
            // Numbers of different models can not be compared
            $table->string('model_version', 20);
            $table->char('photo_sha256', 64);
            // One byte for each number, from -127 to 127
            $table->binary('embedding', 128, true);
            $table->timestamps();
            $table->index(['clinic_id', 'model_version', 'photo_id']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('photo_embeddings');
    }
};
