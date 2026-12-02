<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        // failed_jobs is already created by an earlier migration on fresh installs;
        // this duplicate only creates it where that one didn't run.
        if (Schema::hasTable('failed_jobs')) {
            return;
        }

        Schema::create("failed_jobs", function (Blueprint $table) {
            $table->id();
            $table->string("uuid")->unique();
            $table->text("connection");
            $table->text("queue");
            $table->longText("payload");
            $table->longText("exception");
            $table->timestamp("failed_at")->useCurrent();
        });
    }

    public function down()
    {
        // No-op: rolling this back must not drop failed_jobs, which the earlier
        // migration (or this one's guard) leaves in place.
    }
};
