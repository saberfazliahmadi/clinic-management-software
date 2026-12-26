<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddChartsToPatientsEHRDocumentsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('patients_e_h_r_documents', function (Blueprint $table) {
            $table->string('EHR_document_chart_2')->collation('utf8_general_ci')->nullable()->after('EHR_document_chart_1');
            $table->string('EHR_document_chart_3')->collation('utf8_general_ci')->nullable()->after('EHR_document_chart_2');
            $table->string('EHR_document_chart_4')->collation('utf8_general_ci')->nullable()->after('EHR_document_chart_3');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('patients_e_h_r_documents', function (Blueprint $table) {
            $table->dropColumn([ 'EHR_document_chart_2' , 'EHR_document_chart_3' , 'EHR_document_chart_4' ]);
        });
    }
}
