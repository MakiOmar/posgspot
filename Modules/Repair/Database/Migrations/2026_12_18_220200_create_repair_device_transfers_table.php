<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateRepairDeviceTransfersTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('repair_device_transfers', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('business_id')->unsigned();
            $table->integer('job_sheet_id')->unsigned();

            $table->enum('from_type', ['internal', 'external']);
            $table->integer('from_location_id')->nullable()->unsigned();
            $table->integer('from_external_location_id')->nullable()->unsigned();

            $table->enum('to_type', ['internal', 'external']);
            $table->integer('to_location_id')->nullable()->unsigned();
            $table->integer('to_external_location_id')->nullable()->unsigned();

            $table->enum('status', ['in_transit', 'received', 'cancelled'])->default('in_transit');

            $table->integer('sent_by')->unsigned()->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('send_note')->nullable();

            $table->integer('received_by')->unsigned()->nullable();
            $table->timestamp('received_at')->nullable();
            $table->text('receive_note')->nullable();
            $table->string('external_confirmed_by')->nullable();

            $table->timestamps();

            $table->index('business_id');
            $table->index('job_sheet_id');
            $table->index('status');
            $table->index(['job_sheet_id', 'status']);
            $table->index('to_location_id');
            $table->index('to_external_location_id');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('repair_device_transfers');
    }
}
