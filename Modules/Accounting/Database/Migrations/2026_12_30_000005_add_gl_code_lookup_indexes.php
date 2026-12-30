<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddGlCodeLookupIndexes extends Migration
{
    public function up()
    {
        Schema::table('accounting_accounts', function (Blueprint $table) {
            $table->unique(['business_id', 'gl_code'], 'acct_business_gl_code_unique');
            $table->index(['business_id', 'name'], 'acct_business_name_lookup');
        });
    }

    public function down()
    {
        Schema::table('accounting_accounts', function (Blueprint $table) {
            $table->dropUnique('acct_business_gl_code_unique');
            $table->dropIndex('acct_business_name_lookup');
        });
    }
}
