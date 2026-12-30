<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAccountingJournalProblems extends Migration
{
    public function up()
    {
        Schema::create('accounting_journal_problems', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('source_type', 80);
            $table->unsignedBigInteger('source_id');
            $table->string('source_kind', 40);
            $table->string('source_reference')->nullable();
            $table->text('reason');
            $table->string('status', 20)->default('open');
            $table->unsignedInteger('attempts')->default(1);
            $table->dateTime('last_seen_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'source_type', 'source_id'], 'acct_journal_problem_source_unique');
            $table->index(['business_id', 'status', 'last_seen_at'], 'acct_journal_problem_status_idx');
        });
    }

    public function down()
    {
        Schema::dropIfExists('accounting_journal_problems');
    }
}
