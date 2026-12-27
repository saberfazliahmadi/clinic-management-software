<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The passage looks like an instruction to a computer. NULL: it was read before this was checked
    public function up(): void
    {
        Schema::table('guideline_entries', function (Blueprint $table) {
            $table->boolean('instruction_like')->nullable()->after('has_negation');
        });
    }

    public function down(): void
    {
        Schema::table('guideline_entries', function (Blueprint $table) {
            $table->dropColumn('instruction_like');
        });
    }
};
