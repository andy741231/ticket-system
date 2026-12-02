<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users moved to first_name/last_name (2025_09_15_174730), and the app no
 * longer writes `name`. Existing databases had the column removed by hand;
 * on a fresh install it was still NOT NULL, so creating any user (including
 * the seeded admin) failed. Make it nullable where it still exists rather
 * than dropping it, so no data is lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'name')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('name')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Not reverted: rows created since may have no name.
    }
};
