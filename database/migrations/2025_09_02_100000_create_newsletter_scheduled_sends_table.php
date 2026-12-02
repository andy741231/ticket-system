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
        // newsletter_scheduled_sends is already created by an earlier migration on fresh installs;
        // this duplicate only creates it where that one didn't run.
        if (Schema::hasTable('newsletter_scheduled_sends')) {
            return;
        }

        Schema::create('newsletter_scheduled_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('newsletter_campaigns')->onDelete('cascade');
            $table->foreignId('subscriber_id')->nullable()->constrained('newsletter_subscribers')->onDelete('cascade');
            $table->enum('status', ['pending', 'processing', 'sent', 'failed', 'cancelled'])->default('pending');
            $table->timestamp('scheduled_at');
            $table->timestamp('sent_at')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index('campaign_id');
            $table->index('subscriber_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op: rolling this back must not drop newsletter_scheduled_sends, which the earlier
        // migration (or this one's guard) leaves in place.
    }
};
