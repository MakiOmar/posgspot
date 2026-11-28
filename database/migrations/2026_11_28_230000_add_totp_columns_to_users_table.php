<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'totp_secret')) {
                $table->text('totp_secret')->nullable();
            }
            if (! Schema::hasColumn('users', 'totp_confirmed_at')) {
                $table->timestamp('totp_confirmed_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'totp_last_timestamp')) {
                $table->unsignedInteger('totp_last_timestamp')->nullable();
            }
            if (! Schema::hasColumn('users', 'auth_revoked_at')) {
                $table->timestamp('auth_revoked_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            foreach (['totp_secret', 'totp_confirmed_at', 'totp_last_timestamp', 'auth_revoked_at'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
