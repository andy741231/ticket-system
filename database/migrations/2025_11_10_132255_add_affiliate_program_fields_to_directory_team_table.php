<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('directory_affiliate_programs', function (Blueprint $table) {
            $table->id();
            // Explicit table: constrained() would guess `directory_teams`
            $table->foreignId('directory_team_id')->constrained('directory_team')->onDelete('cascade');
            $table->string('title', 100);
            $table->text('program');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('directory_affiliate_programs');
    }
};
