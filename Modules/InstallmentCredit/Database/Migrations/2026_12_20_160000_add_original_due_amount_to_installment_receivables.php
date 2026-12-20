<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddOriginalDueAmountToInstallmentReceivables extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('installment_receivables')) {
            return;
        }

        if (! Schema::hasColumn('installment_receivables', 'original_due_amount')) {
            Schema::table('installment_receivables', function (Blueprint $table) {
                $table->decimal('original_due_amount', 22, 4)->nullable()->after('due_amount');
            });
        }

        DB::table('installment_receivables')
            ->whereNull('original_due_amount')
            ->update(['original_due_amount' => DB::raw('due_amount')]);
    }

    public function down()
    {
        if (Schema::hasTable('installment_receivables') && Schema::hasColumn('installment_receivables', 'original_due_amount')) {
            Schema::table('installment_receivables', function (Blueprint $table) {
                $table->dropColumn('original_due_amount');
            });
        }
    }
}
