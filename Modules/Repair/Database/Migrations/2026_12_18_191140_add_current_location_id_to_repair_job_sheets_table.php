<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddCurrentLocationIdToRepairJobSheetsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('repair_job_sheets', function (Blueprint $table) {
            $table->integer('current_location_id')
                ->nullable()
                ->unsigned()
                ->after('location_id')
                ->comment('Where the device currently is (staff/POS only)');

            $table->index('current_location_id');
        });

        // Existing job sheets: device is still at the intake location until moved.
        DB::table('repair_job_sheets')
            ->whereNull('current_location_id')
            ->whereNotNull('location_id')
            ->update([
                'current_location_id' => DB::raw('location_id'),
            ]);
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('repair_job_sheets', function (Blueprint $table) {
            $table->dropIndex(['current_location_id']);
            $table->dropColumn('current_location_id');
        });
    }
}
