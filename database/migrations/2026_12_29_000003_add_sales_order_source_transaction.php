<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSalesOrderSourceTransaction extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('transactions', 'source_transaction_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->unsignedInteger('source_transaction_id')->nullable()->unique();
            });
        }

        // Add the FK as a separate, resumable step. Hosted MySQL proxies may
        // drop long-running ALTER TABLE connections after the column exists.
        if (DB::getDriverName() !== 'sqlite' && !$this->foreignKeyExists('transactions', 'transactions_source_transaction_fk')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->foreign('source_transaction_id', 'transactions_source_transaction_fk')
                    ->references('id')->on('transactions')->restrictOnDelete();
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('transactions', 'source_transaction_id')) {
            if (DB::getDriverName() !== 'sqlite') {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->dropForeign('transactions_source_transaction_fk');
                });
            }
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropUnique('transactions_source_transaction_id_unique');
                $table->dropColumn('source_transaction_id');
            });
        }
    }

    private function foreignKeyExists($table, $constraint)
    {
        return !empty(DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [DB::getDatabaseName(), $table, $constraint]
        ));
    }
}
