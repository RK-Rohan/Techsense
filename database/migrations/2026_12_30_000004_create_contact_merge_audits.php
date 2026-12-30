<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateContactMergeAudits extends Migration
{
    public function up()
    {
        if (Schema::hasTable('contact_merge_audits')) return;

        Schema::create('contact_merge_audits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->unsignedInteger('target_contact_id')->index();
            $table->text('source_contact_ids');
            $table->string('status', 24)->default('completed')->index();
            $table->longText('payload');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('contact_merge_audits');
    }
}
