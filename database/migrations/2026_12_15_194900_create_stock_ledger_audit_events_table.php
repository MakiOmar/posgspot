<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_ledger_audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->unsignedInteger('location_id')->index();
            $table->unsignedInteger('product_id')->index();
            $table->unsignedInteger('variation_id');
            $table->string('event_type', 32);
            $table->string('source', 191);
            $table->unsignedInteger('transaction_id')->nullable()->index();
            $table->string('transaction_type', 64)->nullable();
            $table->string('ref_no', 191)->nullable();
            $table->decimal('vld_before', 22, 4)->nullable();
            $table->decimal('vld_after', 22, 4)->nullable();
            $table->decimal('sellable_before', 22, 4)->nullable();
            $table->decimal('sellable_after', 22, 4)->nullable();
            $table->decimal('gap_before', 22, 4)->nullable();
            $table->decimal('gap_after', 22, 4)->nullable();
            $table->string('request_id', 64)->nullable()->index();
            $table->unsignedInteger('user_id')->nullable()->index();
            $table->string('route', 191)->nullable();
            $table->string('ip', 45)->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['variation_id', 'location_id', 'created_at'], 'stock_ledger_audit_var_loc_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_ledger_audit_events');
    }
};
