<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddCategoryAndKbFieldsToCrmEscalations extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('crm_escalations', function (Blueprint $table) {
            $table->string('category', 40)->default('general')->after('description');
            $table->string('kb_article_code', 40)->nullable()->after('category');
            $table->string('kb_dept', 100)->nullable()->after('kb_article_code');
            $table->index('category');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('crm_escalations', function (Blueprint $table) {
            $table->dropIndex(['category']);
            $table->dropColumn(['category', 'kb_article_code', 'kb_dept']);
        });
    }
}
