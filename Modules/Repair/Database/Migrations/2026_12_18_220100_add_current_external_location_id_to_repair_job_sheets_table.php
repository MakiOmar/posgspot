<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCurrentExternalLocationIdToRepairJobSheetsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('repair_job_sheets', function (Blueprint $table) {
            $table->integer('current_external_location_id')
                ->nullable()
                ->unsigned()
                ->after('current_location_id')
                ->comment('External place where the device currently is (staff/POS only)');

            $table->index('current_external_location_id');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('repair_job_sheets', function (Blueprint $table) {
            $table->dropIndex(['current_external_location_id']);
            $table->dropColumn('current_external_location_id');
        });
    }
}
