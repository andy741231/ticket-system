<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * directory_team was created outside this repo, so on a fresh database the
 * migrations that alter it (2025_08_28_165150 modify id, 2025_09_15 split name,
 * 2025_11_10 affiliate programs FK) failed. Create it when missing, in the shape
 * those migrations expect (single `name` column, split later).
 *
 * Existing databases already have the table, so this is a no-op there.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('directory_team')) {
            return;
        }

        Schema::create('directory_team', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email');
            $table->string('degree')->nullable();
            $table->string('title', 500)->nullable();
            $table->text('description')->nullable();
            $table->longText('message')->nullable();
            $table->longText('bio')->nullable();
            $table->string('img', 500)->nullable();
            $table->string('group_1', 100)->nullable();
            $table->string('program', 128)->nullable();
            $table->string('team', 128)->nullable();
            $table->string('department', 128)->nullable();
            $table->timestamp('created')->useCurrent();
        });
    }

    public function down(): void
    {
        // Intentionally left in place: on existing installs the table predates
        // this migration and holds real directory data.
    }
};
