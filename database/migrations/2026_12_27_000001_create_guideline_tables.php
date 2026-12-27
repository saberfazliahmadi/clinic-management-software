<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateGuidelineTables extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // The files are on the private disk "guidelines", in the folder of the clinic
        Schema::create('guidelines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('uploader_user_id');
            $table->string('title');
            $table->string('language', 2);
            $table->unsignedSmallInteger('publication_year');
            $table->string('population', 10);
            $table->string('file_name', 60);
            $table->string('file_type', 4);
            $table->unsignedInteger('file_size');
            $table->char('file_sha256', 64);
            $table->string('status', 10)->default('uploaded');
            // What the AI service said about the file: codes and numbers only
            $table->string('problem', 30)->nullable();
            $table->unsignedSmallInteger('page_count')->nullable();
            $table->text('pages_not_read')->nullable();
            $table->text('parts_not_read')->nullable();
            $table->unsignedInteger('sentences_without_cue')->default(0);
            $table->unsignedInteger('sentences_too_long')->default(0);
            $table->unsignedInteger('entries_left_out')->default(0);
            $table->timestamps();
            // The same file twice would count twice in every search
            $table->unique(['clinic_id', 'file_sha256']);
        });

        Schema::create('guideline_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('guideline_id');
            $table->unsignedSmallInteger('position');
            $table->unsignedSmallInteger('page')->nullable();
            $table->string('section')->nullable();
            $table->string('source', 10);
            $table->string('kind', 20);
            $table->string('population', 10);
            $table->boolean('has_negation');
            // The quote of the file never changes. The text of a doctor stands beside it
            $table->text('original_text');
            $table->text('refined_text')->nullable();
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('trust_level')->default(0);
            // Goes up with every change of the text and every rejection. A confirmation counts only for its own round
            $table->unsignedInteger('review_round')->default(1);
            $table->timestamps();
            $table->unique(['guideline_id', 'position']);
            $table->index(['clinic_id', 'status']);
        });

        // Rows are only added. There is no column for a text
        Schema::create('guideline_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('clinic_id');
            $table->unsignedBigInteger('guideline_entry_id');
            $table->unsignedBigInteger('reviewer_user_id');
            $table->string('decision', 10);
            $table->unsignedInteger('review_round');
            // Without a default value, MariaDB 10.4 changes the first timestamp of a table with every update of the row
            $table->timestamp('created_at')->useCurrent();
            $table->index(['guideline_entry_id', 'review_round']);
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('guideline_reviews');
        Schema::dropIfExists('guideline_entries');
        Schema::dropIfExists('guidelines');
    }
}
