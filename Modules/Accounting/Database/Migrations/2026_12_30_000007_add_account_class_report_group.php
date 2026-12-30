<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddAccountClassReportGroup extends Migration
{
    public function up()
    {
        Schema::table('accounting_account_types', function (Blueprint $table) {
            $table->string('report_group', 40)->nullable()->after('chart_code');
        });
    }

    public function down()
    {
        Schema::table('accounting_account_types', function (Blueprint $table) {
            $table->dropColumn('report_group');
        });
    }
}
